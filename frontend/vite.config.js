import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';

// The dev server must run on the origin listed in the backend's FRONTEND_URL
// and SANCTUM_STATEFUL_DOMAINS (http://localhost:5173) for cookie auth to work.
export default defineConfig({
  plugins: [react(), tailwindcss()],
  server: {
    host: 'localhost',
    port: 5173,
    strictPort: true,
  },
});
