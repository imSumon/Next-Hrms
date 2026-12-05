import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite';

// PAY-M1c-T1D-1S: UAT-only preview of the already built frontend/dist on
// 127.0.0.1:8784, proxying backend paths to the guarded UAT backend on
// 127.0.0.1:8785 (php artisan hrms:serve-uat-database). It never runs the dev
// server, never rebuilds, and does not proxy the UAT demo sign-in route.
const backend = 'http://127.0.0.1:8785';
const backendPaths = ['/api', '/login', '/company', '/logout', '/employees', '/css', '/up', '^/uat-quick-login$'];

// PAY-M1c-T1D-1S-F1: anchor the root to this file's directory (frontend/), so the
// existing frontend/dist resolves whatever the working directory is.
const frontendRoot = fileURLToPath(new URL('.', import.meta.url));

export default defineConfig({
  root: frontendRoot,
  // BUILD-CONFIG-01 (2026-12-05): this file is preview-only and lacks the release-version define,
  // so a build through it produced a blank UAT page. Building with it now fails before any output;
  // UAT builds use the standard vite.config.ts (e.g. vite build --outDir dist-<gate>-<stamp>).
  plugins: [{
    name: 'uat-preview-only',
    apply: 'build',
    buildStart() {
      throw new Error('vite.uat.config.ts is preview-only. Build UAT releases with the standard config: vite build --outDir dist-<gate>-<stamp>');
    },
  }],
  build: { outDir: 'dist' },
  preview: {
    host: '127.0.0.1',
    port: 8784,
    strictPort: true,
    open: false,
    // M1-COMMON-ACCESS (D-LOCAL-01): extra local-development Host names (the Apache HTTPS entry,
    // Require local) come only from the start script's HRMS_LOCAL_DEV_HOSTS; none by default.
    allowedHosts: (process.env.HRMS_LOCAL_DEV_HOSTS ?? '')
      .split(',')
      .map((host) => host.trim().toLowerCase())
      .filter((host) => /^[a-z0-9.-]+$/.test(host)),
    proxy: Object.fromEntries(backendPaths.map((path) => [path, { target: backend, changeOrigin: false }])),
  },
});
