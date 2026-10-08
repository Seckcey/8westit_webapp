import { defineConfig } from '@playwright/test';
export default defineConfig({
  testDir: './tests/ui',
  fullyParallel: false,
  workers: 1,
  reporter: 'line',
  use: {
    baseURL: 'http://127.0.0.1:4173',
    browserName: 'chromium',
    viewport: { width: 1536, height: 1024 },
    launchOptions: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH ? { executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH, args: ['--no-sandbox'] } : {},
    screenshot: 'off', video: 'off', trace: 'off',
  },
  webServer: { command: 'node preview-server.mjs', url: 'http://127.0.0.1:4173', reuseExistingServer: false, env: { BACKLOG_SYNTHETIC: '1' } },
});
