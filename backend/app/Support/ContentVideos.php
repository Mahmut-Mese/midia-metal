<?php

namespace App\Support;

use Closure;

class ContentVideos
{
    public static function rules(): array
    {
        return [
            'videos' => 'nullable|array|list|max:20',
            'videos.*' => 'required|array:url,title',
            'videos.*.url' => ['bail', 'required', 'string', 'max:2048', function (string $attribute, mixed $value, Closure $fail) {
                if (! self::supports($value)) {
                    $fail('Use a YouTube or Vimeo video link, or a direct MP4, WebM or OGV video URL.');
                }
            }],
            'videos.*.title' => 'nullable|string|max:255',
        ];
    }

    public static function supports(string $value): bool
    {
        if ($value === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $value)) {
            return false;
        }

        $parts = parse_url($value);
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        $path = $parts['path'] ?? '';

        if (str_starts_with($value, '/') && ! str_starts_with($value, '//')) {
            return ! isset($parts['host']) && ! isset($parts['scheme']) && (bool) preg_match('/\.(mp4|webm|ogv)$/i', $path);
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        if (! in_array($scheme, ['http', 'https'], true) || ! filter_var($value, FILTER_VALIDATE_URL)) {
            return false;
        }

        $host = strtolower($parts['host'] ?? '');
        $youtubeHosts = ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtube-nocookie.com', 'www.youtube-nocookie.com'];
        $shortYoutubeHosts = ['youtu.be', 'www.youtu.be'];
        $vimeoHosts = ['vimeo.com', 'www.vimeo.com', 'player.vimeo.com'];
        $isProvider = in_array($host, [...$youtubeHosts, ...$shortYoutubeHosts, ...$vimeoHosts], true);
        if ($isProvider && isset($parts['port']) && $parts['port'] !== ($scheme === 'https' ? 443 : 80)) {
            return false;
        }

        parse_str($parts['query'] ?? '', $query);
        if (in_array($host, $youtubeHosts, true)) {
            if ($path === '/watch') {
                return is_string($query['v'] ?? null) && (bool) preg_match('/^[A-Za-z0-9_-]{11}$/D', $query['v']);
            }

            return (bool) preg_match('~^/(embed|shorts)/[A-Za-z0-9_-]{11}/?$~D', $path);
        }
        if (in_array($host, $shortYoutubeHosts, true)) {
            return (bool) preg_match('~^/[A-Za-z0-9_-]{11}/?$~D', $path);
        }
        if (in_array($host, $vimeoHosts, true)) {
            $pattern = $host === 'player.vimeo.com' ? '~^/video/[0-9]+/?$~D' : '~^/[0-9]+/?$~D';

            return (bool) preg_match($pattern, $path)
                && (! isset($query['h']) || (is_string($query['h']) && (bool) preg_match('/^[A-Za-z0-9]+$/D', $query['h'])));
        }

        return (bool) preg_match('/\.(mp4|webm|ogv)$/i', $path);
    }
}
