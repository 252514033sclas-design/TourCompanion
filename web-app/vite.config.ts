import react from '@vitejs/plugin-react'
import tailwindcss from '@tailwindcss/vite'
import { defineConfig } from 'vite'

export default defineConfig({
  plugins: [react(), tailwindcss()],
  server: {
    port: 5173,
    proxy: {
      '/tourcompanion/api': {
        target: 'http://localhost',
        changeOrigin: true,
      },
    },
  },
})
