<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class UploadController extends Controller
{
    public function video(Request $request)
    {
        $request->validate([
            'video' => 'required|file|mimetypes:video/mp4,video/webm,video/ogg|max:102400',
        ]);

        $file = $request->file('video');
        $extension = ['video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/ogg' => 'ogv'][$file->getMimeType()];
        $filename = Str::uuid().'.'.$extension;
        $path = $file->storeAs('uploads/videos', $filename, 'public');

        return response()->json([
            'url' => asset('storage/'.$path),
            'path' => $path,
            'filename' => $filename,
        ], 201);
    }

    /**
     * Handle general image upload.
     */
    public function upload(Request $request)
    {
        $request->validate([
            'image' => 'required|image|mimes:jpeg,png,jpg,gif,svg,webp|max:2048', // 2MB max
        ]);

        if ($request->hasFile('image')) {
            $file = $request->file('image');
            $filename = time().'_'.Str::random(10).'.'.$file->getClientOriginalExtension();
            $path = $file->storeAs('uploads', $filename, 'public');

            return response()->json([
                'url' => asset('storage/'.$path),
                'path' => $path,
                'filename' => $filename,
            ]);
        }

        return response()->json(['error' => 'No image file uploaded'], 400);
    }
}
