import { MAX_CONTENT_VIDEOS, resolveContentVideo, type ContentVideo } from '@/lib/content-videos';

interface VideoPlayerProps {
  video: ContentVideo;
  label?: string;
}

export function ContentVideoPlayer({ video, label = 'Video' }: VideoPlayerProps) {
  const source = resolveContentVideo(video.url);
  if (!source) return null;
  const title = video.title?.trim() || label;
  const className = 'aspect-video w-full rounded-lg bg-slate-950 object-contain';

  return source.kind === 'file' ? (
    <video src={source.src} controls playsInline preload="metadata" aria-label={title} className={className}>
      <a href={source.src}>Watch {title}</a>
    </video>
  ) : (
    <iframe
      src={source.src}
      title={title}
      loading="lazy"
      referrerPolicy="strict-origin-when-cross-origin"
      allow="accelerometer; encrypted-media; gyroscope; picture-in-picture; fullscreen"
      allowFullScreen
      className={`${className} border-0`}
    />
  );
}

interface ContentVideosProps {
  videos?: ContentVideo[] | null;
  title?: string;
  className?: string;
}

/** Static markup: native players do not need a hydrated React island. */
export default function ContentVideos({ videos, title = 'Videos', className = '' }: ContentVideosProps) {
  const playableVideos = Array.isArray(videos)
    ? videos.filter(video => video && typeof video.url === 'string' && resolveContentVideo(video.url)).slice(0, MAX_CONTENT_VIDEOS)
    : [];
  if (!playableVideos.length) return null;

  return (
    <section aria-label={title} className={className} data-content-videos="">
      <h2 className="mb-6 font-sans text-3xl font-semibold text-primary">{title}</h2>
      <div className="grid min-w-0 gap-8">
        {playableVideos.map((video, index) => (
          <figure key={`${video.url}-${index}`} className="min-w-0">
            <ContentVideoPlayer video={video} label={`Video ${index + 1}`} />
            {video.title?.trim() && <figcaption className="mt-3 text-sm leading-relaxed text-[#58657f]">{video.title}</figcaption>}
          </figure>
        ))}
      </div>
    </section>
  );
}
