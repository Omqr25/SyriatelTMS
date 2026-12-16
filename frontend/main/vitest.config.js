import { defineConfig } from 'vitest/config';
import react from '@vitejs/plugin-react';
export default defineConfig({ resolve: { dedupe: ['react', 'react-dom', 'react-toastify', 'lucide-react'] }, plugins: [react()], test: { environment: 'jsdom', clearMocks: true } });
