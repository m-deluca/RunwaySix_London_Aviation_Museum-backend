<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ContactController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ContactTest extends TestCase
{
    private array $payload = [
        'name' => 'Test Visitor',
        'email' => 'visitor@example.com',
        'subject' => 'Museum hours',
        'message' => 'When are you open?',
        'honeypot' => '',
        'turnstile' => 'dummy',
    ];

    private ContactController $controller;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.contact.recipient' => 'museum@example.com',
            'services.contact.turnstile_secret' => 'dummy']);
        $this->controller = new class extends ContactController {
            public array $messages = [];
            public bool $accept = true;

            protected function sendMessage(string $to, string $replyTo, string $body): bool
            {
                $this->messages[] = [$to, $replyTo, $body];
                return $this->accept;
            }
        };
        $this->app->instance(ContactController::class, $this->controller);
        Http::preventStrayRequests();
    }

    public function test_sends_once_without_database_or_returning_personal_data(): void
    {
        Http::fake(['*' => Http::response(['success' => true, 'hostname' => 'example.com'])]);
        DB::enableQueryLog();
        $this->postJson('/api/contact', $this->payload)->assertExactJson(['sent' => true]);
        $this->postJson('/api/contact', $this->payload)->assertStatus(429);
        $this->assertCount(1, $this->controller->messages);
        [$to, $reply, $body] = $this->controller->messages[0];
        $this->assertSame('museum@example.com', $to);
        $this->assertSame('visitor@example.com', $reply);
        $this->assertStringContainsString('Museum hours', $body);
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_failure_allows_retry(): void
    {
        Http::fake(['*' => Http::response(['success' => true, 'hostname' => 'example.com'])]);
        $this->controller->accept = false;
        $this->postJson('/api/contact', $this->payload)->assertStatus(503);
        $this->controller->accept = true;
        $this->postJson('/api/contact', $this->payload)->assertOk();
    }

    public function test_invalid_requests_are_throttled_before_verification(): void
    {
        Http::fake();
        foreach (['email' => "test@example.org\r\nBcc: other@example.org", 'honeypot' => 'bot', 'message' => str_repeat('x', 5001)] as $field => $value) {
            $this->postJson('/api/contact', [$field => $value] + $this->payload)->assertJsonValidationErrors($field);
        }
        $this->postJson('/api/contact', $this->payload)->assertStatus(429);
        Http::assertNothingSent();
    }

    public function test_verification_fails_closed(): void
    {
        Http::fakeSequence()->push(['success' => false])->pushStatus(503);
        $this->postJson('/api/contact', $this->payload)->assertJsonValidationErrors('turnstile');
        $this->postJson('/api/contact', $this->payload)->assertStatus(503);
        $this->assertEmpty($this->controller->messages);
    }

    public function test_rejects_public_host_and_invalid_content(): void
    {
        $this->postJson('https://www.427wing.com/api/contact', $this->payload)->assertStatus(503);
        $this->post('http://localhost/api/contact', $this->payload)->assertStatus(415);
        $this->postJson('http://localhost/api/contact', ['message' => str_repeat('x', 33000)])->assertStatus(413);
    }
}
