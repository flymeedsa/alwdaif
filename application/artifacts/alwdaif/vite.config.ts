import { defineConfig } from "vite";
import react from "@vitejs/plugin-react";
import tailwindcss from "@tailwindcss/vite";
import path from "path";

const rawPort = process.env.PORT;

if (!rawPort) {
  throw new Error(
    "PORT environment variable is required but was not provided.",
  );
}

const port = Number(rawPort);

if (Number.isNaN(port) || port <= 0) {
  throw new Error(`Invalid PORT value: "${rawPort}"`);
}

const basePath = process.env.BASE_PATH;
const apiProxyTarget = process.env.API_PROXY_TARGET;

if (!basePath) {
  throw new Error(
    "BASE_PATH environment variable is required but was not provided.",
  );
}

export default defineConfig({
  base: basePath,
  plugins: [
    react(),
    tailwindcss(),
  ],
  resolve: {
    alias: {
      "@": path.resolve(import.meta.dirname, "src"),
      "@assets": path.resolve(import.meta.dirname, "..", "..", "attached_assets"),
      "@shared/schema": path.resolve(import.meta.dirname, "..", "..", "lib", "db", "src", "schema"),
    },
    dedupe: ["react", "react-dom", "@tiptap/core"],
  },
  root: path.resolve(import.meta.dirname),
  build: {
    outDir: path.resolve(import.meta.dirname, "dist/public"),
    emptyOutDir: true,
    chunkSizeWarningLimit: 1000,
    rollupOptions: {
      output: {
        manualChunks: {
          "vendor-react": ["react", "react-dom"],
          "vendor-query": ["@tanstack/react-query"],
          "vendor-router": ["wouter"],
          "vendor-ui": ["lucide-react"],
        },
      },
    },
  },
  server: {
    port,
    strictPort: true,
    host: "127.0.0.1",
    allowedHosts: ["localhost", "alwdaif.localhost"],
    fs: {
      strict: true,
    },
    ...(apiProxyTarget
      ? {
          proxy: {
            "/api": { target: apiProxyTarget, changeOrigin: true, ws: true },
            "/objects": { target: apiProxyTarget, changeOrigin: true },
          },
        }
      : {}),
  },
  preview: {
    port,
    host: "127.0.0.1",
    allowedHosts: ["localhost", "alwdaif.localhost"],
  },
});
