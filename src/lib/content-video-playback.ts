const initializedVideos = new WeakSet<HTMLVideoElement>();

/** Restart uninitialized players after Astro adopts a page from its inert document. */
export function initializeContentVideoPlayback() {
  document.querySelectorAll<HTMLVideoElement>('[data-content-videos] video').forEach(video => {
    if (initializedVideos.has(video)) return;
    initializedVideos.add(video);

    // Already loaded/playing media must keep its position and buffered data.
    if (video.readyState === HTMLMediaElement.HAVE_NOTHING) video.load();
  });
}
