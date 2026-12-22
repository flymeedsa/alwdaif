/**
 * Central visibility switches. The features and their data remain in the codebase,
 * but their routes and navigation are hidden while these flags are disabled.
 */
export const FEATURE_FLAGS = {
  services: import.meta.env.VITE_ENABLE_SERVICES !== "false",
  community: import.meta.env.VITE_ENABLE_COMMUNITY !== "false",
} as const;

