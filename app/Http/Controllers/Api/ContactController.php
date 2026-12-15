<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class ContactController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $unavailable = response()->json(['sent' => false], 503);
        // The development widget always passes. Never accept it on a hosted site.
        if (! app()->environment('local', 'testing')
            || ! in_array($request->getHost(), ['localhost', '127.0.0.1'], true)
            || ! in_array($request->ip(), ['127.0.0.1', '::1'], true)) {
            return $unavailable;
        }

        if (! $request->isJson()) {
            return response()->json(['sent' => false], 415);
        }
        if (strlen($request->getContent()) > 32768) {
            return response()->json(['sent' => false], 413);
        }
        if ($request->query->count()) {
            return response()->json(['sent' => false], 400);
        }

        // Keep counters and short-lived fingerprints outside the database.
        $cache = Cache::store(app()->runningUnitTests() ? 'array' : 'file');
        $limiter = new RateLimiter($cache);
        foreach ([60 => 3, 3600 => 10] as $seconds => $limit) {
            $key = 'contact:'.$seconds.':'.$request->ip();
            if ($limiter->tooManyAttempts($key, $limit)) {
                return response()->json(['sent' => false], 429)
                    ->header('Retry-After', $limiter->availableIn($key));
            }
            $limiter->hit($key, $seconds);
        }

        $singleLine = ['required', 'string', 'not_regex:/[[:cntrl:]]/'];
        $data = $request->validate([
            'name' => [...$singleLine, 'min:2', 'max:100'],
            'email' => [...$singleLine, 'email:filter', 'max:254'],
            'subject' => [...$singleLine, 'min:5', 'max:150'],
            'message' => ['required', 'string', 'min:10', 'max:5000', 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/'],
            'honeypot' => ['present', 'prohibited'],
            'turnstile' => ['required', 'string', 'max:2048'],
        ]);
        if (array_diff_key($request->all(), $data)) {
            return response()->json(['sent' => false], 400);
        }

        $to = config('services.contact.recipient');
        $secret = config('services.contact.turnstile_secret');
        if (! filter_var($to, FILTER_VALIDATE_EMAIL) || ! $secret) {
            return $unavailable;
        }

        try {
            $check = Http::asForm()->connectTimeout(3)->timeout(8)
                ->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                    'secret' => $secret,
                    'response' => $data['turnstile'],
                ]);
        } catch (ConnectionException) {
            return $unavailable;
        }
        if (! $check->successful()) {
            return $unavailable;
        }
        // Cloudflare dummy credentials return example.com and omit the action.
        if ($check->json('success') !== true || $check->json('hostname') !== 'example.com') {
            return response()->json(['errors' => ['turnstile' => ['Verification failed. Please try again.']]], 422);
        }

        $body = "Name: {$data['name']}\nEmail: {$data['email']}\nSubject: {$data['subject']}\n\n{$data['message']}";
        $key = 'contact:message:'.hash_hmac('sha256', $body, config('app.key'));
        if (! $cache->add($key, true, 300)) {
            return response()->json(['sent' => false], 429);
        }

        try {
            $sent = $this->sendMessage($to, $data['email'], $body);
        } catch (\Throwable) {
            $sent = false;
        }
        if (! $sent) {
            $cache->forget($key);
            return $unavailable;
        }

        return response()->json(['sent' => true]);
    }

    protected function sendMessage(string $to, string $replyTo, string $body): bool
    {
        return mail($to, 'London Aviation Museum - Website Enquiry', quoted_printable_encode($body), [
            'From' => 'London Aviation Museum <info@427wing.com>',
            'Reply-To' => $replyTo,
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => 'quoted-printable',
        ]);
    }
}
