// A request hostname or query parameter must never be able to open QA to search.
export const indexingEnabled = import.meta.env.MIDIA_LIVE_BUILD === true
  && process.env.MIDIA_SEARCH_INDEXING === 'enabled';

export const noIndex = 'noindex, nofollow';

export function pageRobots(enabled: boolean, status: number, canonicalPath?: string, excluded = false) {
  return enabled && status === 200 && canonicalPath && !excluded ? 'index, follow' : noIndex;
}
