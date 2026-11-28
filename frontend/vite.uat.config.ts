import { fileURLToPath } from 'node:url';
import { defineConfig } from 'vite';

// PAY-M1c-T1D-1S: UAT-only preview of the already built frontend/dist on
// 127.0.0.1:8784, proxying backend paths to the guarded UAT backend on
// 127.0.0.1:8785 (php artisan hrms:serve-uat-database). It never runs the dev
// server, never rebuilds, and does not proxy the UAT demo sign-in route.
const backend = 'http://127.0.0.1:8785';
const backendPaths = ['/api', '/login', '/company', '/logout', '/employees', '/css', '/up'];

// PAY-M1c-T1D-1S-F1: anchor the root to this file's directory (frontend/), so the
// existing frontend/dist resolves whatever the working directory is.
const frontendRoot = fileURLToPath(new URL('.', import.meta.url));

export default defineConfig({
  root: frontendRoot,
  build: { outDir: 'dist' },
  preview: {
    host: '127.0.0.1',
    port: 8784,
    strictPort: true,
    open: false,
    proxy: Object.fromEntries(backendPaths.map((path) => [path, { target: backend, changeOrigin: false }])),
  },
});
