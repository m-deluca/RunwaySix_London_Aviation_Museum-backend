<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EventsBlog;
use App\Services\PostImage;
use Illuminate\Http\Request;

class EventsBlogController extends Controller
{
    public function index(Request $request)
    {
        $title =  $request->input('title', '');

        $eventsBlogQuery = EventsBlog::query();

        //Filter: partial text search on event/blog title
        if(!empty($title)) {
            $eventsBlogQuery->where('title', 'LIKE', '%' . $title . '%');
        }

        if ($request->filled('post_type')) {
            $eventsBlogQuery->where('post_type',$request->input('post_type'));
        }

        $eventsBlog = $eventsBlogQuery->orderBy('created_at', 'desc')->get();

        return response()->json($eventsBlog);
    }

    /**
     * Show a specific event/blog with its details
     * 
     * @param EventsBlog $eventsBlog The event/blog to show (route model binding)
     * @return EventsBlog The event/blog details as JSON response
     */

    public function show(EventsBlog $eventsBlog) 
    {

        return response()->json($eventsBlog);
    }

    public function featured()
    {
    $posts = EventsBlog::orderBy('created_at', 'desc')
        ->limit(2)
        ->get();

    return response()->json($posts);
    }

    public function store(Request $request, PostImage $images)
    {
        return $this->savePost($request, new EventsBlog, $images);
    }

    public function update(Request $request, EventsBlog $eventsBlog, PostImage $images)
    {
        return $this->savePost($request, $eventsBlog, $images);
    }

    private function savePost(Request $request, EventsBlog $post, PostImage $images)
    {
        $creating = ! $post->exists;
        $presence = $creating ? 'required' : 'sometimes|required';
        $fields = $request->validate([
            'title' => $presence.'|string|max:255',
            'post_type' => $presence.'|in:event,blog',
            'event_date' => 'nullable|date',
            'event_time' => 'nullable|string|max:100',
            'location' => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'content' => 'nullable|string',
            'image_path' => 'missing',
            'image' => 'bail|sometimes|required|file|max:5120|mimetypes:image/jpeg,image/png,image/webp|extensions:jpg,jpeg,png,webp|prohibited_if:remove_image,1',
            'remove_image' => 'sometimes|in:0,1',
        ], [
            'image.max' => 'Choose an image of 5 MB or less.',
            'image.mimetypes' => 'Choose a JPEG, PNG or WebP image.',
        ]);

        $oldPath = $post->image_path;
        $remove = $request->boolean('remove_image');
        $newPath = isset($fields['image']) ? $images->store($fields['image']) : null;
        unset($fields['image'], $fields['remove_image']);
        if ($newPath || $remove) {
            $fields['image_path'] = $newPath;
        }

        try {
            $post->fill($fields)->saveOrFail();
        } catch (\Throwable $e) {
            $images->discard($newPath);
            throw $e;
        }
        if ($newPath || $remove) {
            $images->discard($oldPath);
        }

        return response()->json($post, $creating ? 201 : 200);
    }

     /**
     * Delete an event/blog
     * 
     * @param EventsBlog $eventsBlog The event/blog to delete (route model binding)
     * @return void
     */
    public function destroy(EventsBlog $eventsBlog)
    {
        $eventsBlog->delete();
        return response()->json(['message' => 'Event/Blog deleted']);
    }

    /**
    * Admin endpoint to list all events/blogs including soft-deleted ones
    * 
    * @return Collection of EventsBlogs
    */

        public function adminIndex()
    {
        $eventsBlogs = EventsBlog::withTrashed()->orderBy('created_at', 'desc')->get();

        return response()->json($eventsBlogs);
    }

     /**
     * Restore a soft-deleted event/blog
     * 
     * @param int $id The ID of the event/blog to restore
     * @return EventsBlog The restored event/blog as JSON response, or error message if not found or not deleted
     */
    public function restore($id)
    {
        $eventsBlog = EventsBlog::withTrashed()->findOrFail($id);

        if ($eventsBlog->trashed()) {
            $eventsBlog->restore();
            return response()->json($eventsBlog);
        } else {
            return response()->json(['message' => 'Event/Blog is not deleted'], 400);
        }
    }

}
