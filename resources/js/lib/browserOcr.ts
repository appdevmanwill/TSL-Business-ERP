export type ClientOcrPayload = {
  kind: "pdf" | "image";
  text: string;
  pages_read: number[];
  pages_total: number;
  manual_pages: number[];
  ocr_used: boolean;
};

export type OcrProgress = {
  fileIndex: number;
  totalFiles: number;
  fileName: string;
  stage: string;
  percent?: number;
};

export type BrowserOcrBatchResult = {
  results: Record<string, ClientOcrPayload>;
  warnings: string[];
};

const MAX_TEXT_CHARS = 30000;
const MIN_SELECTABLE_PAGE_CHARS = 30;
const MAX_CANVAS_DIMENSION = 2400;
const RENDER_SCALE = 2.0;

let pdfWorkerConfigured = false;

export function isOcrCandidateFile(file: File): "pdf" | "image" | null {
  const name = file.name.toLowerCase();
  const type = (file.type || "").toLowerCase();
  if (type === "application/pdf" || name.endsWith(".pdf")) {
    return "pdf";
  }
  if (
    type === "image/png" ||
    type === "image/jpeg" ||
    type === "image/webp" ||
    /\.(png|jpe?g|webp)$/i.test(name)
  ) {
    return "image";
  }
  return null;
}

function cleanText(raw: string): string {
  return raw
    .replace(/\u0000/g, "")
    .replace(/\r\n?/g, "\n")
    .replace(/[ \t]+\n/g, "\n")
    .replace(/\n{3,}/g, "\n\n")
    .trim();
}

async function loadPdfJs() {
  const pdfjs = await import("pdfjs-dist");
  if (!pdfWorkerConfigured) {
    const worker = new Worker(
      new URL("pdfjs-dist/build/pdf.worker.min.mjs", import.meta.url),
      { type: "module" },
    );
    pdfjs.GlobalWorkerOptions.workerPort = worker;
    pdfWorkerConfigured = true;
  }
  return pdfjs;
}

function formatPdfTextItems(items: unknown[]): string {
  const lines: string[] = [];
  let currentLine = "";
  let lastY: number | null = null;

  for (const rawItem of items) {
    if (!rawItem || typeof rawItem !== "object") continue;
    const item = rawItem as {
      str?: string;
      hasEOL?: boolean;
      transform?: number[];
    };
    const str = typeof item.str === "string" ? item.str : "";
    const y =
      Array.isArray(item.transform) && typeof item.transform[5] === "number"
        ? Math.round(item.transform[5])
        : null;

    if (lastY !== null && y !== null && Math.abs(y - lastY) > 3) {
      if (currentLine.trim()) lines.push(currentLine.trim());
      currentLine = "";
    }

    if (str) {
      currentLine += currentLine && !currentLine.endsWith(" ") ? ` ${str}` : str;
    }

    if (item.hasEOL) {
      if (currentLine.trim()) lines.push(currentLine.trim());
      currentLine = "";
      lastY = null;
    } else if (y !== null) {
      lastY = y;
    }
  }

  if (currentLine.trim()) lines.push(currentLine.trim());
  return cleanText(lines.join("\n"));
}

async function renderPdfPageToCanvas(
  page: {
    getViewport: (opts: { scale: number }) => { width: number; height: number };
    render: (opts: {
      canvasContext: CanvasRenderingContext2D;
      viewport: { width: number; height: number };
      canvas: HTMLCanvasElement;
    }) => { promise: Promise<void> };
  },
): Promise<HTMLCanvasElement> {
  const baseViewport = page.getViewport({ scale: 1 });
  const maxDim = Math.max(baseViewport.width, baseViewport.height, 1);
  const scale = Math.min(RENDER_SCALE, MAX_CANVAS_DIMENSION / maxDim);
  const viewport = page.getViewport({ scale: Math.max(scale, 1) });

  const canvas = document.createElement("canvas");
  canvas.width = Math.max(1, Math.ceil(viewport.width));
  canvas.height = Math.max(1, Math.ceil(viewport.height));
  const ctx = canvas.getContext("2d", { willReadFrequently: true });
  if (!ctx) {
    throw new Error("Browser canvas 2D context is unavailable.");
  }

  ctx.fillStyle = "#ffffff";
  ctx.fillRect(0, 0, canvas.width, canvas.height);

  await page.render({ canvasContext: ctx, viewport, canvas }).promise;
  return canvas;
}

export async function extractFilesInBrowser(
  files: File[],
  maxPdfPages: number,
  onProgress?: (progress: OcrProgress) => void,
): Promise<BrowserOcrBatchResult> {
  const results: Record<string, ClientOcrPayload> = {};
  const warnings: string[] = [];
  const candidates = files
    .map((file, index) => ({ file, index, kind: isOcrCandidateFile(file) }))
    .filter(
      (entry): entry is { file: File; index: number; kind: "pdf" | "image" } =>
        entry.kind !== null,
    );

  if (!candidates.length) {
    return { results, warnings };
  }

  let tesseractWorker: Awaited<
    ReturnType<(typeof import("tesseract.js"))["createWorker"]>
  > | null = null;
  let activeFileLabel = "";
  let activeFileIndex = 0;
  let activeStagePrefix = "";

  const ensureTesseractWorker = async () => {
    if (tesseractWorker) return tesseractWorker;
    onProgress?.({
      fileIndex: activeFileIndex,
      totalFiles: candidates.length,
      fileName: activeFileLabel,
      stage: "Loading browser OCR engine (cached after first scan)…",
    });
    const { createWorker } = await import("tesseract.js");
    tesseractWorker = await createWorker("eng", 1, {
      logger: (message) => {
        if (message.status === "recognizing text") {
          onProgress?.({
            fileIndex: activeFileIndex,
            totalFiles: candidates.length,
            fileName: activeFileLabel,
            stage: activeStagePrefix || "Running OCR…",
            percent: Math.round((message.progress || 0) * 100),
          });
        } else if (message.status === "loading language traineddata") {
          onProgress?.({
            fileIndex: activeFileIndex,
            totalFiles: candidates.length,
            fileName: activeFileLabel,
            stage: "Downloading English OCR data (cached in browser)…",
            percent: Math.round((message.progress || 0) * 100),
          });
        }
      },
    });
    return tesseractWorker;
  };

  try {
    for (let position = 0; position < candidates.length; position++) {
      const { file, index, kind } = candidates[position];
      activeFileIndex = position + 1;
      activeFileLabel = file.name;

      try {
        if (kind === "image") {
          activeStagePrefix = "Reading receipt image with browser OCR";
          onProgress?.({
            fileIndex: activeFileIndex,
            totalFiles: candidates.length,
            fileName: file.name,
            stage: activeStagePrefix,
          });
          const worker = await ensureTesseractWorker();
          const recognised = await worker.recognize(file);
          const text = cleanText(recognised?.data?.text || "").slice(
            0,
            MAX_TEXT_CHARS,
          );
          if (text) {
            results[String(index)] = {
              kind: "image",
              text,
              pages_read: [1],
              pages_total: 1,
              manual_pages: [],
              ocr_used: true,
            };
          } else {
            warnings.push(
              `Browser OCR found no readable text in ${file.name}. It will still be uploaded for manual review.`,
            );
          }
          continue;
        }

        onProgress?.({
          fileIndex: activeFileIndex,
          totalFiles: candidates.length,
          fileName: file.name,
          stage: "Opening PDF in browser…",
        });

        const pdfjs = await loadPdfJs();
        const bytes = new Uint8Array(await file.arrayBuffer());
        const loadingTask = pdfjs.getDocument({ data: bytes });
        const pdf = await loadingTask.promise;

        try {
          const totalPages = pdf.numPages;
          const pageLimit = Math.max(1, Math.min(totalPages, maxPdfPages || 12));
          const pageTexts: string[] = [];
          const ocrPagesRead: number[] = [];
          const manualPages: number[] = [];
          let ocrUsed = false;

          for (let pageNum = 1; pageNum <= pageLimit; pageNum++) {
            onProgress?.({
              fileIndex: activeFileIndex,
              totalFiles: candidates.length,
              fileName: file.name,
              stage: `Checking PDF page ${pageNum} of ${totalPages}…`,
            });

            const page = await pdf.getPage(pageNum);
            try {
              const textContent = await page.getTextContent();
              const selectable = formatPdfTextItems(
                (textContent?.items as unknown[]) || [],
              );

              if (selectable.length >= MIN_SELECTABLE_PAGE_CHARS) {
                pageTexts.push(selectable);
                continue;
              }

              activeStagePrefix = `Running OCR on PDF page ${pageNum} of ${totalPages}`;
              onProgress?.({
                fileIndex: activeFileIndex,
                totalFiles: candidates.length,
                fileName: file.name,
                stage: activeStagePrefix,
                percent: 0,
              });

              const canvas = await renderPdfPageToCanvas(
                page as unknown as Parameters<typeof renderPdfPageToCanvas>[0],
              );
              try {
                const worker = await ensureTesseractWorker();
                const recognised = await worker.recognize(canvas);
                const ocrText = cleanText(recognised?.data?.text || "");
                ocrUsed = true;
                if (ocrText) {
                  pageTexts.push(ocrText);
                  ocrPagesRead.push(pageNum);
                } else if (selectable) {
                  pageTexts.push(selectable);
                  manualPages.push(pageNum);
                } else {
                  manualPages.push(pageNum);
                }
              } finally {
                canvas.width = 0;
                canvas.height = 0;
              }
            } finally {
              page.cleanup();
            }
          }

          for (let pageNum = pageLimit + 1; pageNum <= totalPages; pageNum++) {
            manualPages.push(pageNum);
          }

          const combined = cleanText(pageTexts.join("\n\n")).slice(
            0,
            MAX_TEXT_CHARS,
          );
          if (combined) {
            results[String(index)] = {
              kind: "pdf",
              text: combined,
              pages_read: ocrPagesRead,
              pages_total: totalPages,
              manual_pages: manualPages,
              ocr_used: ocrUsed,
            };
          } else {
            warnings.push(
              `Browser OCR found no readable text in ${file.name}. It will still be uploaded for manual review.`,
            );
          }
        } finally {
          await loadingTask.destroy();
        }
      } catch (err) {
        const message =
          err instanceof Error && err.message
            ? err.message
            : "Browser OCR could not read this file.";
        warnings.push(
          `${file.name}: ${message} The file will still be uploaded for server extraction or manual review.`,
        );
      }
    }
  } finally {
    if (tesseractWorker) {
      try {
        await tesseractWorker.terminate();
      } catch {
        // Ignore cleanup errors.
      }
    }
  }

  return { results, warnings };
}
