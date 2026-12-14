import react from '@vitejs/plugin-react'
import { defineConfig } from 'vitest/config'

const apiProxyTarget = process.env.API_PROXY_TARGET ?? 'http://127.0.0.1:8080'

export default defineConfig({
    plugins: [react()],
    server: {
        host: '0.0.0.0',
        port: 5173,
        strictPort: true,
        proxy: {
            '/imports': {
                target: apiProxyTarget,
                changeOrigin: true,
                timeout: 0,
                proxyTimeout: 0,
            },
        },
    },
    test: {
        environment: 'jsdom',
        setupFiles: './src/test-setup.ts',
    },
})
