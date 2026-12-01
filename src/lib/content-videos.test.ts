import { describe, expect, it } from 'vitest';
import { resolveContentVideo } from './content-videos';

describe('content video URLs', () => {
  it.each([
    ['/storage/uploads/workshop.mp4', '/storage/uploads/workshop.mp4'],
    ['/storage/uploads/workshop.WEBM?download=1#t=10', '/storage/uploads/workshop.WEBM?download=1#t=10'],
    ['https://cdn.example.com/workshop.ogv?signature=abc', 'https://cdn.example.com/workshop.ogv?signature=abc'],
    ['http://localhost:8000/storage/workshop.mp4', 'http://localhost:8000/storage/workshop.mp4'],
    [' https://cdn.example.com/workshop.mp4 ', 'https://cdn.example.com/workshop.mp4'],
  ])('accepts a playable file: %s', (url, src) => {
    expect(resolveContentVideo(url)).toEqual({ kind: 'file', src });
  });

  it.each([
    'https://www.youtube.com/watch?v=dQw4w9WgXcQ&feature=share',
    'https://m.youtube.com/watch?v=dQw4w9WgXcQ',
    'https://youtube.com/embed/dQw4w9WgXcQ',
    'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ',
    'https://youtube.com/shorts/dQw4w9WgXcQ',
    'https://youtu.be/dQw4w9WgXcQ?si=abc',
    'https://www.youtu.be/dQw4w9WgXcQ/',
  ])('normalizes YouTube without autoplay or tracking parameters: %s', url => {
    expect(resolveContentVideo(url)).toEqual({ kind: 'embed', src: 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ' });
  });

  it.each([
    ['https://vimeo.com/123456789', 'https://player.vimeo.com/video/123456789'],
    ['https://www.vimeo.com/123456789/?autoplay=1', 'https://player.vimeo.com/video/123456789'],
    ['https://player.vimeo.com/video/123456789?h=abc123&autoplay=1', 'https://player.vimeo.com/video/123456789?h=abc123'],
  ])('normalizes Vimeo and retains private video hashes: %s', (url, src) => {
    expect(resolveContentVideo(url)).toEqual({ kind: 'embed', src });
  });

  it.each([
    '',
    'javascript:alert(1)',
    'data:video/mp4;base64,AAAA',
    '//evil.example/video.mp4',
    'https://user:password@cdn.example/video.mp4',
    'https://www.youtube.com.evil.example/watch?v=dQw4w9WgXcQ',
    'https://youtu.be.evil.example/dQw4w9WgXcQ',
    'https://www.youtube.com@evil.example/watch?v=dQw4w9WgXcQ',
    'https://www.youtube.com:444/embed/dQw4w9WgXcQ',
    'https://youtube.com/watch?v=invalid',
    'https://youtube.com/embed/dQw4w9WgXcQ/extra',
    'https://youtu.be/dQw4w9WgXcQ/extra',
    'https://youtube.com/arbitrary.mp4',
    'https://vimeo.com/not-a-video',
    'https://player.vimeo.com:444/video/1234',
    'https://player.vimeo.com/video/1234?h=%22onload%3Dalert(1)',
    'https://player.vimeo.com/video/1234?h=',
    'https://example.com/embed/anything',
    'https://example.com/file.html?format=.mp4',
    'https://example.com/my video.mp4',
    'https:////example.com/video.mp4',
    'https://example.com\\@evil.example/video.mp4',
    '/\\evil.example/video.mp4',
    '/video.mp4\n',
    'https://example.com/video\u0000.mp4',
    '/video.mov',
  ])('rejects unsupported or unsafe video URLs: %s', url => {
    expect(resolveContentVideo(url)).toBeNull();
  });

  it('rejects oversized URLs and malformed saved values', () => {
    expect(resolveContentVideo(`https://example.com/${'x'.repeat(2048)}.mp4`)).toBeNull();
    expect(resolveContentVideo(null as unknown as string)).toBeNull();
  });
});
