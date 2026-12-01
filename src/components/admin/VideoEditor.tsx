import { useEffect, useRef, useState } from 'react';
import { Loader2, Plus, Trash2, Upload } from 'lucide-react';
import { apiFetch } from '@/lib/api';
import { ContentVideoPlayer } from '@/components/ContentVideos';
import { MAX_CONTENT_VIDEOS, resolveContentVideo, type ContentVideo } from '@/lib/content-videos';

interface VideoEditorProps {
  value: ContentVideo[];
  onChange: (videos: ContentVideo[]) => void;
  onUploadingChange: (uploading: boolean) => void;
}

const MAX_VIDEO_BYTES = 100 * 1024 * 1024;

export default function VideoEditor({ value, onChange, onUploadingChange }: VideoEditorProps) {
  const [url, setUrl] = useState('');
  const [title, setTitle] = useState('');
  const [error, setError] = useState('');
  const [uploading, setUploading] = useState(false);
  const fileInput = useRef<HTMLInputElement>(null);
  const upload = useRef<AbortController | null>(null);
  const latest = useRef({ value, onChange, onUploadingChange });
  latest.current = { value, onChange, onUploadingChange };

  useEffect(() => () => { upload.current?.abort(); }, []);

  const append = (video: ContentVideo) => {
    const current = latest.current;
    if (current.value.length >= MAX_CONTENT_VIDEOS) {
      setError(`You can add up to ${MAX_CONTENT_VIDEOS} videos.`);
      return;
    }
    current.onChange([...current.value, video]);
    setUrl('');
    setTitle('');
    setError('');
  };

  const addLink = () => {
    if (upload.current) return;
    const source = url.trim();
    if (source.length > 2048 || !resolveContentVideo(source)) {
      setError('Enter a YouTube or Vimeo link, or a direct MP4, WebM or OGV video URL.');
      return;
    }
    append({ url: source, title: title.trim() });
  };

  const uploadFile = async (file?: File) => {
    if (!file || upload.current) return;
    if (fileInput.current) fileInput.current.value = '';
    if (!/\.(mp4|webm|ogv)$/i.test(file.name)
      || (file.type && !['video/mp4', 'video/webm', 'video/ogg', 'application/ogg'].includes(file.type))) {
      setError('Choose an MP4, WebM or OGV video file.');
      return;
    }
    if (file.size > MAX_VIDEO_BYTES) {
      setError('Video is too large. The maximum size is 100MB.');
      return;
    }
    const controller = new AbortController();
    upload.current = controller;
    setUploading(true);
    setError('');
    latest.current.onUploadingChange(true);
    const body = new FormData();
    body.append('video', file);
    try {
      const result = await apiFetch<{ url: string }>('/admin/upload-video', {
        method: 'POST', body, signal: controller.signal,
      });
      if (controller.signal.aborted) return;
      if (!resolveContentVideo(result.url)) throw new Error('The server returned an invalid video URL.');
      append({ url: result.url, title: title.trim() });
    } catch (cause) {
      if (!controller.signal.aborted) {
        setError(cause instanceof Error ? cause.message : 'Video upload failed. Please try again.');
      }
    } finally {
      if (!controller.signal.aborted) {
        upload.current = null;
        setUploading(false);
        latest.current.onUploadingChange(false);
      }
    }
  };

  const full = value.length >= MAX_CONTENT_VIDEOS;
  return (
    <section aria-label="Videos" className="space-y-4 rounded-lg border border-slate-200 bg-slate-50 p-4">
      <div>
        <h3 className="text-sm font-semibold text-[#10275c]">Videos</h3>
        <p className="mt-1 text-xs text-slate-600">Upload a video or add a YouTube, Vimeo or direct video link. Videos appear below the page content.</p>
      </div>
      {value.map((video, index) => (
        <div key={`${index}:${video.url}`} className="space-y-3 rounded-lg border border-slate-200 bg-white p-3">
          <div className="flex items-end gap-3">
            <label className="min-w-0 flex-1 text-sm font-medium text-slate-700">
              Video {index + 1} title
              <input type="text" maxLength={255} value={video.title || ''} placeholder="Optional title"
                onChange={event => onChange(value.map((item, itemIndex) => itemIndex === index ? { ...item, title: event.target.value } : item))}
                className="mt-1 block w-full rounded-md border border-gray-300 p-2 text-sm" />
            </label>
            <button type="button" aria-label={`Remove video ${index + 1}`} onClick={() => onChange(value.filter((_, itemIndex) => itemIndex !== index))}
              className="flex h-10 items-center gap-2 rounded-md border border-red-200 px-3 text-sm text-red-600 hover:bg-red-50">
              <Trash2 className="h-4 w-4" /> Remove
            </button>
          </div>
          <ContentVideoPlayer video={video} label={`Video ${index + 1}`} />
          <p className="break-all text-xs text-slate-500">{video.url}</p>
        </div>
      ))}
      {!full && <fieldset disabled={uploading} className="space-y-3 disabled:opacity-60">
        <label className="block text-sm font-medium text-slate-700">
          Video title (optional)
          <input type="text" maxLength={255} value={title} onChange={event => setTitle(event.target.value)}
            onKeyDown={event => { if (event.key === 'Enter') { event.preventDefault(); addLink(); } }}
            className="mt-1 block w-full rounded-md border border-gray-300 p-2 text-sm" />
        </label>
        <label className="block text-sm font-medium text-slate-700">
          Video URL
          <input type="text" inputMode="url" maxLength={2048} value={url} placeholder="https://www.youtube.com/watch?v=…"
            onChange={event => { setUrl(event.target.value); setError(''); }}
            onKeyDown={event => { if (event.key === 'Enter') { event.preventDefault(); addLink(); } }}
            className="mt-1 block w-full rounded-md border border-gray-300 p-2 text-sm" />
        </label>
        <div className="flex flex-wrap items-center gap-3">
          <button type="button" onClick={addLink} disabled={!url.trim() || uploading}
            className="flex items-center gap-2 rounded-md bg-orange px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">
            <Plus className="h-4 w-4" /> Add video
          </button>
          <span className="text-xs text-slate-500">or</span>
          <button type="button" onClick={() => fileInput.current?.click()} disabled={uploading}
            className="flex items-center gap-2 rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-slate-700">
            {uploading ? <Loader2 className="h-4 w-4 animate-spin" /> : <Upload className="h-4 w-4" />}
            {uploading ? 'Uploading video…' : 'Upload video'}
          </button>
          <input ref={fileInput} type="file" aria-label="Upload video file" className="hidden" accept=".mp4,.webm,.ogv,video/mp4,video/webm,video/ogg"
            onChange={event => { void uploadFile(event.target.files?.[0]); }} />
        </div>
        <p className="text-xs text-slate-500">MP4, WebM or OGV, up to 100MB each. Add up to {MAX_CONTENT_VIDEOS} videos.</p>
      </fieldset>}
      {full && <p className="text-xs text-slate-600">Maximum of {MAX_CONTENT_VIDEOS} videos reached. Remove a video to add another.</p>}
      {uploading && <p role="status" className="text-sm text-slate-600">Uploading video. Please wait before saving.</p>}
      {error && <p role="alert" className="text-sm text-red-600">{error}</p>}
    </section>
  );
}
