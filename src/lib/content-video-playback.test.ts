import { afterEach, describe, expect, it, vi } from 'vitest';
import { initializeContentVideoPlayback } from './content-video-playback';

afterEach(() => {
  document.body.innerHTML = '';
  vi.restoreAllMocks();
});

describe('content video playback after navigation', () => {
  it('starts new uninitialized players and leaves other media alone', () => {
    document.body.innerHTML = '<section data-content-videos><video src="/clip.mp4"></video></section><video src="/unrelated.mp4"></video>';
    const load = vi.spyOn(HTMLMediaElement.prototype, 'load').mockImplementation(() => {});

    initializeContentVideoPlayback();

    expect(load).toHaveBeenCalledOnce();
    expect(load.mock.instances[0]).toBe(document.querySelector('[data-content-videos] video'));
  });

  it('does not restart the same player for repeated lifecycle events but loads the next page', () => {
    document.body.innerHTML = '<section data-content-videos><video src="/first.mp4"></video></section>';
    const load = vi.spyOn(HTMLMediaElement.prototype, 'load').mockImplementation(() => {});
    initializeContentVideoPlayback();
    initializeContentVideoPlayback();
    expect(load).toHaveBeenCalledOnce();

    document.body.innerHTML = '<section data-content-videos><video src="/second.mp4"></video></section>';
    initializeContentVideoPlayback();
    expect(load).toHaveBeenCalledTimes(2);
  });

  it('preserves a player that has already loaded its media', () => {
    document.body.innerHTML = '<section data-content-videos><video src="/playing.mp4"></video></section>';
    const video = document.querySelector('video')!;
    Object.defineProperty(video, 'readyState', { value: HTMLMediaElement.HAVE_CURRENT_DATA });
    video.currentTime = 3;
    const load = vi.spyOn(HTMLMediaElement.prototype, 'load').mockImplementation(() => {});

    initializeContentVideoPlayback();

    expect(load).not.toHaveBeenCalled();
    expect(video.currentTime).toBe(3);
  });
});
