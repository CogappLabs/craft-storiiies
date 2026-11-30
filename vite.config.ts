import { resolve } from "node:path";
import { defineConfig } from "vite";

const fieldDir = resolve(import.meta.dirname, "src/web/assets/field");

export default defineConfig({
  define: { "process.env.NODE_ENV": JSON.stringify("production") },
  build: {
    outDir: resolve(fieldDir, "dist"),
    emptyOutDir: true,
    minify: true,
    lib: {
      entry: resolve(fieldDir, "src/main.tsx"),
      formats: ["iife"],
      name: "StoriiiesField",
      fileName: () => "field.js",
      cssFileName: "field",
    },
  },
});
