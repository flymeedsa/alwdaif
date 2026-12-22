export function toDisplayUrl(url: string | null | undefined): string | null {
  if (!url) return null;
  return url.startsWith("/objects/") ? `/api${url}` : url;
}
