import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { apiFetch } from '@/lib/api';
import AdminServices from './AdminServices';
import AdminBlog from './AdminBlog';
import AdminPortfolio from './AdminPortfolio';

const state = vi.hoisted(() => ({
  records: [] as Record<string, unknown>[],
  reload: vi.fn(),
  upload: null as Promise<{ url: string }> | null,
}));

vi.mock('@/lib/api', () => ({ apiFetch: vi.fn() }));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('@/hooks/use-paginated-admin-list', () => ({
  usePaginatedAdminList: () => ({
    items: state.records, setItems: vi.fn(), reload: state.reload, setPage: vi.fn(),
    loading: false, page: 1, total: state.records.length, lastPage: 1,
  }),
}));
vi.mock('@/components/admin/ListPagination', () => ({ default: () => null }));
vi.mock('@/components/admin/ImageUpload', () => ({
  default: ({ label, value, onChange }: { label?: string; value: string; onChange: (value: string) => void }) => label
    ? <label>{label}<input value={value || ''} onChange={event => onChange(event.target.value)} /></label>
    : null,
}));
vi.mock('@/components/admin/SectionTemplateEditor', () => ({
  default: ({ label, value, onChange }: { label: string; value: string; onChange: (value: string) => void }) =>
    <label>{label}<textarea value={value} onChange={event => onChange(event.target.value)} /></label>,
}));

beforeEach(() => {
  vi.clearAllMocks();
  state.records = [];
  state.upload = null;
  vi.mocked(apiFetch).mockImplementation(async (endpoint, options) => {
    if (endpoint === '/admin/upload-video') return await (state.upload || Promise.resolve({ url: '/storage/uploads/demo.mp4' })) as never;
    if (options?.method === 'POST' || options?.method === 'PUT') return {} as never;
    if (endpoint.startsWith('/admin/blog')) return { data: state.records, last_page: 1 } as never;
    return [] as never;
  });
});
afterEach(cleanup);

const editors = [
  { name: 'service', Component: AdminServices, add: 'Add Service', save: 'Save Service', endpoint: '/admin/services', image: 'Service Image', content: 'Content' },
  { name: 'blog post', Component: AdminBlog, add: 'Add Post', save: 'Save Post', endpoint: '/admin/blog', image: 'Post Image', content: 'Content' },
  { name: 'portfolio project', Component: AdminPortfolio, add: 'Add Project', save: 'Save Project', endpoint: '/admin/portfolio', image: 'Main Project Image (required)', content: 'Description' },
];

const savedPayload = (endpoint: string, method: string) => {
  const call = vi.mocked(apiFetch).mock.calls.find(([url, options]) => url === endpoint && options?.method === method);
  return call ? JSON.parse(call[1]!.body as string) : undefined;
};

describe.each(editors)('Videos in the $name editor', ({ Component, add, save, endpoint, image, content }) => {
  it('adds a video and its title to a new record without changing its text or main image', async () => {
    const { container } = render(<Component />);
    fireEvent.click(await screen.findByRole('button', { name: add }));
    fireEvent.change(container.querySelector('form input[required]')!, { target: { value: 'New installation' } });
    fireEvent.change(screen.getByLabelText(image), { target: { value: '/images/installation.webp' } });
    fireEvent.change(screen.getByLabelText(content), { target: { value: '<p>Installation details</p>' } });
    fireEvent.change(screen.getByLabelText('Video URL'), { target: { value: 'https://youtu.be/dQw4w9WgXcQ' } });
    fireEvent.change(screen.getByLabelText('Video title (optional)'), { target: { value: 'Installation walkthrough' } });
    fireEvent.click(screen.getByRole('button', { name: 'Add video' }));
    expect(screen.getByLabelText('Video 1 title')).toHaveValue('Installation walkthrough');
    fireEvent.click(screen.getByRole('button', { name: save }));

    await waitFor(() => expect(savedPayload(endpoint, 'POST')).toMatchObject({
      title: 'New installation',
      image: '/images/installation.webp',
      [content === 'Description' ? 'description' : 'content']: '<p>Installation details</p>',
      videos: [{ url: 'https://youtu.be/dQw4w9WgXcQ', title: 'Installation walkthrough' }],
    }));
  });

  it('loads saved videos, removes one, and persists the remaining video with an edited title', async () => {
    state.records = [{
      id: 7, title: 'Existing installation', image: '/images/original.webp', active: true,
      content: '<p>Keep content</p>', description: '<p>Keep description</p>',
      gallery: ['/images/gallery.webp'], features: ['Survey', 'Installation'],
      author: 'Original author', category: 'Projects', published_at: '2026-01-01T12:00:00Z',
      videos: [
        { url: '/storage/uploads/first.mp4', title: 'First video' },
        { url: 'https://vimeo.com/123456789', title: 'Second video' },
      ],
    }];
    render(<Component />);
    fireEvent.click(await screen.findByRole('button', { name: 'Edit Existing installation' }));
    expect(screen.getByLabelText('Video 1 title')).toHaveValue('First video');
    expect(screen.getByLabelText('Video 2 title')).toHaveValue('Second video');
    fireEvent.click(screen.getByRole('button', { name: 'Remove video 1' }));
    fireEvent.change(screen.getByLabelText('Video 1 title'), { target: { value: 'Completed installation' } });
    fireEvent.click(screen.getByRole('button', { name: save }));

    await waitFor(() => expect(savedPayload(`${endpoint}/7`, 'PUT')).toMatchObject({
      image: '/images/original.webp',
      content: '<p>Keep content</p>', description: '<p>Keep description</p>',
      gallery: ['/images/gallery.webp'], features: ['Survey', 'Installation'], author: 'Original author',
      videos: [{ url: 'https://vimeo.com/123456789', title: 'Completed installation' }],
    }));
  });

  it('saves an empty video array when the last saved video is removed', async () => {
    state.records = [{
      id: 8, title: 'Video to remove', image: '/images/original.webp', active: true,
      published_at: '2026-01-01T12:00:00Z',
      videos: [{ url: '/storage/uploads/old.webm', title: 'Old video' }],
    }];
    render(<Component />);
    fireEvent.click(await screen.findByRole('button', { name: 'Edit Video to remove' }));
    fireEvent.click(screen.getByRole('button', { name: 'Remove video 1' }));
    fireEvent.click(screen.getByRole('button', { name: save }));
    await waitFor(() => expect(savedPayload(`${endpoint}/8`, 'PUT')).toMatchObject({ videos: [] }));
  });

  it('waits for a video upload before allowing the record to be saved', async () => {
    let finishUpload!: (value: { url: string }) => void;
    state.upload = new Promise(resolve => { finishUpload = resolve; });
    const { container } = render(<Component />);
    fireEvent.click(await screen.findByRole('button', { name: add }));
    fireEvent.change(container.querySelector('form input[required]')!, { target: { value: 'Uploaded installation' } });
    fireEvent.change(screen.getByLabelText(image), { target: { value: '/images/installation.webp' } });
    fireEvent.change(screen.getByLabelText('Upload video file'), { target: { files: [new File(['video'], 'installation.mp4', { type: 'video/mp4' })] } });
    await waitFor(() => expect(screen.getByRole('button', { name: save })).toBeDisabled());
    expect(savedPayload(endpoint, 'POST')).toBeUndefined();

    await act(async () => { finishUpload({ url: '/storage/uploads/installation.mp4' }); });
    await waitFor(() => expect(screen.getByRole('button', { name: save })).toBeEnabled());
    fireEvent.click(screen.getByRole('button', { name: save }));
    await waitFor(() => expect(savedPayload(endpoint, 'POST')?.videos).toEqual([
      expect.objectContaining({ url: '/storage/uploads/installation.mp4' }),
    ]));
  });

  it('does not attach a cancelled upload to a different draft or leave saving disabled', async () => {
    let finishUpload!: (value: { url: string }) => void;
    state.upload = new Promise(resolve => { finishUpload = resolve; });
    const { container } = render(<Component />);
    fireEvent.click(await screen.findByRole('button', { name: add }));
    fireEvent.change(screen.getByLabelText('Upload video file'), { target: { files: [new File(['video'], 'cancelled.mp4', { type: 'video/mp4' })] } });
    await waitFor(() => expect(screen.getByRole('button', { name: save })).toBeDisabled());
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));

    fireEvent.click(screen.getByRole('button', { name: add }));
    expect(screen.getByRole('button', { name: save })).toBeEnabled();
    fireEvent.change(container.querySelector('form input[required]')!, { target: { value: 'Different draft' } });
    fireEvent.change(screen.getByLabelText(image), { target: { value: '/images/different.webp' } });
    await act(async () => { finishUpload({ url: '/storage/uploads/cancelled.mp4' }); });
    expect(screen.queryByLabelText('Video 1 title')).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: save }));
    await waitFor(() => expect(savedPayload(endpoint, 'POST')).toMatchObject({ title: 'Different draft', videos: [] }));
  });
});
