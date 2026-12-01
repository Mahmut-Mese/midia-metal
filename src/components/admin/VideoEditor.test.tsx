import { useState } from 'react';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { apiFetch } from '@/lib/api';
import type { ContentVideo } from '@/lib/content-videos';
import VideoEditor from './VideoEditor';

vi.mock('@/lib/api', () => ({ apiFetch: vi.fn() }));

function Editor({ initial = [] }: { initial?: ContentVideo[] }) {
  const [videos, setVideos] = useState(initial);
  const [uploading, setUploading] = useState(false);
  return <>
    <VideoEditor value={videos} onChange={setVideos} onUploadingChange={setUploading} />
    <output data-testid="saved-videos">{JSON.stringify(videos)}</output>
    <button disabled={uploading}>Save</button>
  </>;
}

beforeEach(() => vi.clearAllMocks());
afterEach(cleanup);

describe('Video editor', () => {
  it('rejects unsafe links without changing saved videos', () => {
    render(<Editor />);
    fireEvent.change(screen.getByLabelText('Video URL'), { target: { value: 'javascript:alert(1)' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add video' }));
    expect(screen.getByRole('alert')).toHaveTextContent('Enter a YouTube or Vimeo link');
    expect(screen.getByTestId('saved-videos')).toHaveTextContent('[]');
  });

  it('rejects unsupported or oversized files before sending them', () => {
    render(<Editor />);
    const input = screen.getByLabelText('Upload video file');
    fireEvent.change(input, { target: { files: [new File(['text'], 'fake.mp4', { type: 'text/html' })] } });
    expect(screen.getByRole('alert')).toHaveTextContent('Choose an MP4');
    const huge = new File(['video'], 'large.mp4', { type: 'video/mp4' });
    Object.defineProperty(huge, 'size', { value: 100 * 1024 * 1024 + 1 });
    fireEvent.change(input, { target: { files: [huge] } });
    expect(screen.getByRole('alert')).toHaveTextContent('maximum size is 100MB');
    expect(apiFetch).not.toHaveBeenCalled();
  });

  it('keeps edits and removals made while a new video uploads', async () => {
    let resolve!: (result: { url: string }) => void;
    vi.mocked(apiFetch).mockReturnValue(new Promise(done => { resolve = done; }));
    render(<Editor initial={[{ url: '/storage/first.mp4', title: 'First' }, { url: '/storage/second.mp4', title: 'Second' }]} />);
    const file = new File(['video'], 'upload.webm', { type: 'video/webm' });
    fireEvent.change(screen.getByLabelText('Upload video file'), { target: { files: [file] } });
    expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled();
    fireEvent.change(screen.getByLabelText('Video 2 title'), { target: { value: 'Edited while uploading' } });
    fireEvent.click(screen.getByRole('button', { name: 'Remove video 1' }));
    await act(async () => resolve({ url: '/storage/new.webm' }));
    expect(JSON.parse(screen.getByTestId('saved-videos').textContent!)).toEqual([
      { url: '/storage/second.mp4', title: 'Edited while uploading' },
      { url: '/storage/new.webm', title: '' },
    ]);
    expect(screen.getByRole('button', { name: 'Save' })).toBeEnabled();
    expect((vi.mocked(apiFetch).mock.calls[0][1]?.body as FormData).get('video')).toBe(file);
  });

  it('shows upload failures and allows retry without losing existing videos', async () => {
    vi.mocked(apiFetch).mockRejectedValueOnce(new Error('Upload was rejected'));
    render(<Editor initial={[{ url: '/storage/keep.mp4' }]} />);
    const file = new File(['video'], 'clip.mp4', { type: 'video/mp4' });
    fireEvent.change(screen.getByLabelText('Upload video file'), { target: { files: [file] } });
    await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Upload was rejected'));
    expect(screen.getByRole('button', { name: 'Upload video' })).toBeEnabled();
    expect(screen.getByTestId('saved-videos')).toHaveTextContent('/storage/keep.mp4');
    expect(screen.getByRole('button', { name: 'Save' })).toBeEnabled();
  });

  it('aborts a cancelled form upload and ignores its late response', async () => {
    let resolve!: (result: { url: string }) => void;
    vi.mocked(apiFetch).mockReturnValue(new Promise(done => { resolve = done; }));
    const onChange = vi.fn();
    const { unmount } = render(<VideoEditor value={[]} onChange={onChange} onUploadingChange={vi.fn()} />);
    fireEvent.change(screen.getByLabelText('Upload video file'), { target: { files: [new File(['video'], 'old.mp4', { type: 'video/mp4' })] } });
    const signal = vi.mocked(apiFetch).mock.calls[0][1]?.signal;
    unmount();
    expect(signal?.aborted).toBe(true);
    render(<Editor />);
    await act(async () => resolve({ url: '/storage/old.mp4' }));
    expect(onChange).not.toHaveBeenCalled();
    expect(screen.getByTestId('saved-videos')).toHaveTextContent('[]');
  });
});
