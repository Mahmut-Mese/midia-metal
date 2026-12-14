import { describe, expect, it } from 'vitest';
import { indexingEnabled, noIndex, pageRobots } from './search-indexing';

describe('search publication', () => {
  it('keeps non-live builds excluded', () => {
    expect(indexingEnabled).toBe(false);
    expect(pageRobots(false, 200, '/shop')).toBe(noIndex);
  });

  it('allows published pages with canonical URLs', () => {
    for (const path of ['/', '/shop/bowl', '/services/ventilation', '/blog?page=2']) {
      expect(pageRobots(true, 200, path)).toBe('index, follow');
    }
  });

  it('honours page exclusions and refuses missing, failed or unclassified pages', () => {
    expect(pageRobots(true, 200, '/account', true)).toBe(noIndex);
    expect(pageRobots(true, 200)).toBe(noIndex);
    for (const status of [301, 404, 500, 503]) {
      expect(pageRobots(true, status, '/shop/bowl')).toBe(noIndex);
    }
  });
});
