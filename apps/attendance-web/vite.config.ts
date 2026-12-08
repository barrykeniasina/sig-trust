import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// Served under https://localhost:9443/attendance/ by the SIG gateway.
export default defineConfig({
  base: '/attendance/',
  plugins: [react()],
  build: { sourcemap: false, assetsInlineLimit: 0 },
});
