import { fileURLToPath } from 'node:url';
import { defineConfig, loadEnv } from 'vite';
import { apiBaseUrl } from './apiBaseUrl.mjs';

const root = fileURLToPath(new URL('.', import.meta.url));

export default defineConfig(({ mode, command }) => {
  apiBaseUrl(loadEnv(mode, root).VITE_API_URL, command === 'build' || mode === 'production');
  return { root, resolve: { dedupe: ['react', 'react-dom', 'react-toastify', 'lucide-react'] } };
});
