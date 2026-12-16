import { defineConfig, loadEnv } from 'vite';
import { apiBaseUrl } from './apiBaseUrl.mjs';

export default defineConfig(({ mode, command }) => {
  apiBaseUrl(loadEnv(mode, process.cwd()).VITE_API_URL, command === 'build' || mode === 'production');
  return { resolve: { dedupe: ['react', 'react-dom', 'react-toastify', 'lucide-react'] } };
});
