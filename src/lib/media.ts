// Each deployment serves its own copy of these catalogue uploads.
const CATALOGUE_UPLOAD_HOSTS = new Set([
  "midiametal.com",
  "www.midiametal.com",
  "test.midiametal.com",
  "api-test.midiawork.com",
  "test.midiawork.com",
  "staging-api.midiawork.com",
]);

const mediaPath = (value: unknown, fallback: string) => {
  if (typeof value !== "string") return fallback;
  const trimmed = value.trim();
  if (!trimmed) return fallback;
  if (/^(?:https?:)?\/\//i.test(trimmed)) {
    try {
      const parsed = new URL(trimmed.startsWith("//") ? "https:" + trimmed : trimmed);
      const isLocalBackend = ["localhost", "127.0.0.1"].includes(parsed.hostname) && parsed.port === "8000";
      if ((isLocalBackend || CATALOGUE_UPLOAD_HOSTS.has(parsed.hostname)) && parsed.pathname.startsWith("/storage/")) {
        return `${parsed.pathname}${parsed.search}${parsed.hash}`;
      }
      return parsed.href;
    } catch {
      return fallback;
    }
  }
  if (trimmed.startsWith("/uploads/")) return `/storage${trimmed}`;
  if (trimmed.startsWith("uploads/")) return `/storage/${trimmed}`;
  if (trimmed.startsWith("/storage/") || trimmed.startsWith("/images/") || trimmed.startsWith("/logo")) return trimmed;
  if (trimmed.startsWith("storage/")) return `/${trimmed}`;
  if (trimmed.startsWith("/")) return trimmed;
  return `/${trimmed}`;
};

// Give public photos a stable cache key separate from pre-launch noindex responses.
// Keep signed URLs, existing versions, external hosts and private files intact.
export function versionCatalogueImage(path: string): string {
  return /^\/storage\/(?:uploads|product-content)\/[^/?#]+\.(?:avif|gif|jpe?g|png|webp)$/i.test(path)
    ? path + "?v=1"
    : path;
}

export const normalizeMediaUrl = (value: unknown, fallback = "/logo.png") => {
  const path = mediaPath(value, fallback);
  return import.meta.env.MIDIA_LIVE_BUILD === true ? versionCatalogueImage(path) : path;
};
