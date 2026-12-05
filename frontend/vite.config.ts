import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';

// BRAND-BLADE: the release version has one source, the repository's root VERSION
// file, shared with Laravel (config/release.php). The build fails if it is missing.
const releaseVersion = readFileSync(fileURLToPath(new URL('../VERSION', import.meta.url)), 'utf8').trim();
if (!/^\d+\.\d+\.\d+$/.test(releaseVersion)) {
  throw new Error('The root VERSION file must contain a version such as 1.2.3.');
}

export default defineConfig({
  plugins: [react(), tailwindcss()],
  define: { __NREE_RELEASE_VERSION__: JSON.stringify(releaseVersion) },
  server: {
    port: 5174,
    strictPort: true,
    proxy: {
      '/api': { target: 'http://localhost:8000', changeOrigin: false },
      '/login': { target: 'http://localhost:8000', changeOrigin: false },
      // UAT-LOGIN-01B: local UAT demo sign-in; Laravel registers it only on a server started with --uat-demo-login.
      '/uat-demo-login': { target: 'http://localhost:8000', changeOrigin: false },
      '/company': { target: 'http://localhost:8000', changeOrigin: false },
      '/logout': { target: 'http://localhost:8000', changeOrigin: false },
      '/employees': { target: 'http://localhost:8000', changeOrigin: false },
      '/css': { target: 'http://localhost:8000', changeOrigin: false },
    },
  },
});
