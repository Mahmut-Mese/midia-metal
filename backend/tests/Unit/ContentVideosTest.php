<?php

namespace Tests\Unit;

use App\Support\ContentVideos;
use PHPUnit\Framework\TestCase;

class ContentVideosTest extends TestCase
{
    public function test_supported_video_sources(): void
    {
        foreach ([
            '/storage/uploads/videos/demo.mp4',
            '/demo.WEBM?signature=abc#t=3',
            'https://cdn.example.com:8443/movie.ogv',
            'http://localhost:8000/storage/uploads/video.mp4',
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ&feature=share',
            'https://m.youtube.com/shorts/dQw4w9WgXcQ',
            'https://youtu.be/dQw4w9WgXcQ?si=abc',
            'https://www.youtu.be/dQw4w9WgXcQ/',
            'https://youtube-nocookie.com/embed/dQw4w9WgXcQ',
            'https://www.youtube.com:443/embed/dQw4w9WgXcQ/',
            'https://vimeo.com/123456789',
            'https://player.vimeo.com/video/123456789?h=abc123',
        ] as $url) {
            $this->assertTrue(ContentVideos::supports($url), $url);
        }
    }

    public function test_invalid_or_unsafe_sources_are_rejected(): void
    {
        foreach ([
            '', 'demo.mp4', '//example.com/demo.mp4', 'javascript:alert(1)', 'data:video/mp4;base64,test',
            'ftp://example.com/movie.mp4', 'https://user:password@example.com/movie.mp4',
            'https://example.com/movie.html', 'https://example.com/movie.mp4/extra',
            "https://example.com/mo\nvie.mp4", 'https://example.com\movie.mp4',
            'https://youtube.com:8443/watch?v=dQw4w9WgXcQ', 'https://youtube.com/movie.mp4',
            'https://youtube.com/watch?v=bad', 'https://youtu.be/dQw4w9WgXcQ/extra',
            'https://youtube.com/watch?v[]=dQw4w9WgXcQ',
            'https://youtube.com.evil.test/watch?v=dQw4w9WgXcQ',
            'https://vimeo.com/channels/123456789', 'https://player.vimeo.com/video/abc',
            'https://player.vimeo.com/video/123?h[]=abc', 'https://vimeo.com/123?h=bad-token',
        ] as $url) {
            $this->assertFalse(ContentVideos::supports($url), $url);
        }
    }
}
