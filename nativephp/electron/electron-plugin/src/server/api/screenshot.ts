import { app, BrowserWindow, dialog, Notification, shell } from 'electron';
import * as fs from 'fs/promises';
import * as path from 'path';

export type ScreenshotMode = 'full-page' | 'viewport';

const STYLE_ELEMENT_ID = '__pantau_fullpage_screenshot_style';
const MAX_CAPTURE_WIDTH = 4096;
const MAX_CAPTURE_HEIGHT = 16384;

function buildDefaultFileName(pageTitle: string, mode: ScreenshotMode): string {
    const now = new Date();
    const pad = (n: number): string => String(n).padStart(2, '0');
    const timestamp = `${now.getFullYear()}${pad(now.getMonth() + 1)}${pad(now.getDate())}-${pad(now.getHours())}${pad(now.getMinutes())}${pad(now.getSeconds())}`;

    const slug = pageTitle
        .toLowerCase()
        .replace(/^pantau\s*-\s*/i, '')
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 40);

    const suffix = mode === 'full-page' ? 'fullpage' : 'viewport';
    const base = slug.length > 0 ? slug : 'halaman';

    return `pantau-${base}-${suffix}-${timestamp}.png`;
}

async function waitForLayoutSettled(webContents: Electron.WebContents, delayMs: number): Promise<void> {
    await webContents.executeJavaScript(
        `new Promise((resolve) => {
            requestAnimationFrame(() => {
                requestAnimationFrame(() => {
                    setTimeout(resolve, ${delayMs});
                });
            });
        })`,
        true,
    );
}

async function captureFullPagePng(win: BrowserWindow): Promise<Buffer> {
    const { webContents } = win;
    const wasAttached = webContents.debugger.isAttached();

    let savedScrollX = 0;
    let savedScrollY = 0;

    if (!wasAttached) {
        webContents.debugger.attach('1.3');
    }

    try {
        const metrics = (await webContents.executeJavaScript(
            `(() => {
                const scrollX = window.scrollX || window.pageXOffset || 0;
                const scrollY = window.scrollY || window.pageYOffset || 0;

                let styleEl = document.getElementById('${STYLE_ELEMENT_ID}');
                if (!styleEl) {
                    styleEl = document.createElement('style');
                    styleEl.id = '${STYLE_ELEMENT_ID}';
                    styleEl.textContent = \`
                        html, body, #app,
                        [data-slot="sidebar-wrapper"],
                        [data-slot="sidebar-inset"] {
                            overflow: visible !important;
                            max-height: none !important;
                            max-width: none !important;
                            width: max-content !important;
                            min-width: 100% !important;
                            height: auto !important;
                        }
                        main,
                        .overflow-x-auto,
                        .overflow-x-clip,
                        .overflow-y-auto {
                            overflow: visible !important;
                            max-height: none !important;
                            max-width: none !important;
                        }
                        [data-slot="sidebar-container"] {
                            position: absolute !important;
                            height: 100% !important;
                        }
                    \`;
                    document.head.appendChild(styleEl);
                }

                const docEl = document.documentElement;
                const body = document.body;
                const width = Math.max(
                    docEl ? docEl.scrollWidth : 0,
                    body ? body.scrollWidth : 0,
                    window.innerWidth || 0
                );
                const height = Math.max(
                    docEl ? docEl.scrollHeight : 0,
                    body ? body.scrollHeight : 0,
                    window.innerHeight || 0
                );

                window.scrollTo(0, 0);

                return { width, height, scrollX, scrollY };
            })()`,
            true,
        )) as { width: number; height: number; scrollX: number; scrollY: number };

        savedScrollX = metrics.scrollX || 0;
        savedScrollY = metrics.scrollY || 0;

        const targetWidth = Math.min(MAX_CAPTURE_WIDTH, Math.max(1, Math.ceil(metrics.width)));
        const targetHeight = Math.min(MAX_CAPTURE_HEIGHT, Math.max(1, Math.ceil(metrics.height)));

        await webContents.debugger.sendCommand('Emulation.setDeviceMetricsOverride', {
            width: targetWidth,
            height: targetHeight,
            deviceScaleFactor: 1,
            mobile: false,
        });

        await waitForLayoutSettled(webContents, 180);

        const result = (await webContents.debugger.sendCommand('Page.captureScreenshot', {
            format: 'png',
            fromSurface: true,
            captureBeyondViewport: true,
        })) as { data: string };

        return Buffer.from(result.data, 'base64');
    } finally {
        try {
            await webContents.debugger.sendCommand('Emulation.clearDeviceMetricsOverride');
        } catch {
            // Ignore cleanup failure when debugger or window is already tearing down.
        }

        try {
            await webContents.executeJavaScript(
                `(() => {
                    const styleEl = document.getElementById('${STYLE_ELEMENT_ID}');
                    if (styleEl) {
                        styleEl.remove();
                    }
                    window.scrollTo(${Number(savedScrollX) || 0}, ${Number(savedScrollY) || 0});
                })()`,
                true,
            );
        } catch {
            // Ignore DOM cleanup failure.
        }

        if (!wasAttached && webContents.debugger.isAttached()) {
            try {
                webContents.debugger.detach();
            } catch {
                // Ignore detach failure.
            }
        }
    }
}

async function captureViewportPng(win: BrowserWindow): Promise<Buffer> {
    const image = await win.webContents.capturePage();
    return image.toPNG();
}

export async function captureWindowScreenshot(
    targetWindow?: BrowserWindow,
    mode: ScreenshotMode = 'full-page',
): Promise<void> {
    const win =
        targetWindow && !targetWindow.isDestroyed()
            ? targetWindow
            : (BrowserWindow.getFocusedWindow() ?? BrowserWindow.getAllWindows().find((w) => !w.isDestroyed()));

    if (!win) {
        dialog.showErrorBox('Gagal Mengambil Screenshot', 'Tidak ada jendela aplikasi yang aktif.');
        return;
    }

    try {
        const pngBuffer = mode === 'full-page' ? await captureFullPagePng(win) : await captureViewportPng(win);

        let defaultDir: string;
        try {
            defaultDir = app.getPath('pictures');
        } catch {
            defaultDir = app.getPath('desktop');
        }

        const defaultFileName = buildDefaultFileName(win.getTitle(), mode);
        const saveResult = await dialog.showSaveDialog(win, {
            title: mode === 'full-page' ? 'Simpan Screenshot Full Page' : 'Simpan Screenshot Layar Aktif',
            defaultPath: path.join(defaultDir, defaultFileName),
            filters: [{ name: 'PNG Image', extensions: ['png'] }],
        });

        if (saveResult.canceled || !saveResult.filePath) {
            return;
        }

        const outputPath = saveResult.filePath.toLowerCase().endsWith('.png')
            ? saveResult.filePath
            : `${saveResult.filePath}.png`;

        await fs.writeFile(outputPath, pngBuffer);

        if (Notification.isSupported()) {
            const notification = new Notification({
                title: 'Screenshot Tersimpan',
                body: `Disimpan ke ${path.basename(outputPath)} (klik untuk membuka folder)`,
            });
            notification.on('click', () => {
                shell.showItemInFolder(outputPath);
            });
            notification.show();
        }
    } catch (error) {
        const message = error instanceof Error ? error.message : String(error);
        dialog.showErrorBox('Gagal Mengambil Screenshot', `Terjadi kesalahan saat mengambil screenshot:\n${message}`);
    }
}
