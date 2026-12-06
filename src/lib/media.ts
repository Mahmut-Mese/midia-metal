/**
 * Hosts whose uploaded files were copied to production storage. Their /storage/ URLs are served
 * from the current site instead, so public pages never depend on a test server that blocks crawlers.
 */
const NON_PRODUCTION_MEDIA_HOSTS = new Set([
  "api-test.midiawork.com",
  "staging-api.midiawork.com",
  "test.midiametal.com",
]);

export const normalizeMediaUrl = (value: unknown, fallback = "/logo.png") => {
  if (typeof value !== "string") return fallback;
  const trimmed = value.trim();
  if (!trimmed) return fallback;
  if (trimmed.startsWith("http://") || trimmed.startsWith("https://")) {
    try {
      const parsed = new URL(trimmed);
      const isLocalBackend = ["localhost", "127.0.0.1"].includes(parsed.hostname) && parsed.port === "8000";
      const isNonProductionHost = isLocalBackend || NON_PRODUCTION_MEDIA_HOSTS.has(parsed.hostname.toLowerCase());
      if (isNonProductionHost && parsed.pathname.startsWith("/storage/")) {
        return `${parsed.pathname}${parsed.search}${parsed.hash}`;
      }
    } catch {
      return trimmed;
    }

    return trimmed;
  }
  if (trimmed.startsWith("/uploads/")) return `/storage${trimmed}`;
  if (trimmed.startsWith("uploads/")) return `/storage/${trimmed}`;
  if (trimmed.startsWith("/storage/") || trimmed.startsWith("/images/") || trimmed.startsWith("/logo")) return trimmed;
  if (trimmed.startsWith("storage/")) return `/${trimmed}`;
  if (trimmed.startsWith("/")) return trimmed;
  return `/${trimmed}`;
};
