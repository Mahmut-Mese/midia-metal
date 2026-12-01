import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import ContentVideos from './ContentVideos';

afterEach(cleanup);

describe('public content videos', () => {
  it('renders uploaded videos with native controls, accessible titles, and no autoplay', () => {
    render(<ContentVideos videos={[{ url: '/storage/workshop.mp4', title: 'Workshop tour' }]} />);
    const player = screen.getByLabelText('Workshop tour');
    expect(player.tagName).toBe('VIDEO');
    expect(player).toHaveAttribute('src', '/storage/workshop.mp4');
    expect(player).toHaveAttribute('controls');
    expect(player).toHaveAttribute('playsinline');
    expect(player).toHaveAttribute('preload', 'metadata');
    expect(player).not.toHaveAttribute('autoplay');
    expect(screen.getByText('Workshop tour')).toBeInTheDocument();
  });

  it('renders a responsive provider player with a default accessible title', () => {
    render(<ContentVideos videos={[{ url: 'https://youtu.be/dQw4w9WgXcQ?autoplay=1' }]} />);
    const player = screen.getByTitle('Video 1');
    expect(player).toHaveAttribute('src', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ');
    expect(player).toHaveAttribute('loading', 'lazy');
    expect(player).toHaveAttribute('allowfullscreen');
    expect(player).toHaveClass('aspect-video', 'w-full');
    expect(player.getAttribute('allow')).not.toContain('autoplay');
  });

  it('omits invalid sources while escaping captions', () => {
    const { container } = render(<ContentVideos videos={[
      { url: 'javascript:alert(1)' },
      { url: 'https://evil.example/embed/123' },
      { url: '/safe.webm', title: '<script>alert(1)</script>' },
    ]} />);
    expect(container.querySelectorAll('video')).toHaveLength(1);
    expect(container.querySelectorAll('iframe,script')).toHaveLength(0);
    expect(screen.getByText('<script>alert(1)</script>')).toBeInTheDocument();
  });

  it.each([
    { videos: undefined },
    { videos: null },
    { videos: [] },
    { videos: [{ url: 'https://example.com/not-a-video' }] },
  ])('does not add an empty Videos section for $videos', ({ videos }) => {
    const { container } = render(<ContentVideos videos={videos} />);
    expect(container).toBeEmptyDOMElement();
  });
});
