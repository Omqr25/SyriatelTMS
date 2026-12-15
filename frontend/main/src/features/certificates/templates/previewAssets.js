import { getCertificateAssets, getCertificateFont } from '../../../Api/certificateApi';

let assets;
const faces = new Map();

export function certificateAssets() {
  assets ??= getCertificateAssets().catch(error => { assets = undefined; throw error; });
  return assets;
}

export async function loadCertificateFonts(families, metrics) {
  await Promise.all(families.flatMap(family => Object.entries(metrics[family]).map(([style, face]) => {
    const alias = certificateFont(family, style, face.sha256);
    if (!faces.has(alias)) {
      faces.set(alias, getCertificateFont(family, style).then(bytes =>
        new FontFace(alias, bytes).load()).then(font => document.fonts.add(font))
        .catch(error => { faces.delete(alias); throw error; }));
    }
    return faces.get(alias);
  })));
}

export const certificateFont = (family, style, hash) => `certificate-${family}-${style}-${hash.slice(0, 8)}`;

function imageBlob(canvas) {
  return new Promise((resolve, reject) => {
    canvas.toBlob(image => image ? resolve(image) : reject(new Error('Background preview failed')), 'image/png');
  });
}

export async function backgroundImage(blob, mime, signal, maxEdge = 2600) {
  if (mime !== 'application/pdf') return blob;
  const [{ GlobalWorkerOptions, getDocument }, { default: worker }] = await Promise.all([
    import('pdfjs-dist'),
    import('pdfjs-dist/build/pdf.worker.min.mjs?url'),
  ]);
  GlobalWorkerOptions.workerSrc = worker;
  const task = getDocument({
    data: new Uint8Array(await blob.arrayBuffer()), isEvalSupported: false,
    useSystemFonts: true, enableXfa: false, disableFontFace: false, useWorkerFetch: false,
    // Preserve PDF.js 5 JPEG colors in Chromium for both preview sizes.
    isImageDecoderSupported: globalThis.chrome ? false : undefined,
    maxImageSize: 8000000,
  });
  const abort = () => { void task.destroy().catch(() => {}); };
  signal.addEventListener('abort', abort, { once: true });
  try {
    if (signal.aborted) throw new DOMException('Aborted', 'AbortError');
    const document = await task.promise;
    const page = await document.getPage(1);
    const unit = page.getViewport({ scale: 1 });
    const scale = Math.min(3, maxEdge / Math.max(unit.width, unit.height));
    const viewport = page.getViewport({ scale });
    const canvas = window.document.createElement('canvas');
    canvas.width = Math.ceil(viewport.width);
    canvas.height = Math.ceil(viewport.height);
    await page.render({ canvas, viewport, annotationMode: 0 }).promise;
    return await imageBlob(canvas);
  } finally {
    signal.removeEventListener('abort', abort);
    await task.destroy();
  }
}

export async function thumbnailImage(blob, mime, signal) {
  const maxEdge = 480;
  if (mime === 'application/pdf') return backgroundImage(blob, mime, signal, maxEdge);
  const image = await createImageBitmap(blob);
  try {
    signal.throwIfAborted();
    if (Math.max(image.width, image.height) <= maxEdge) return blob;
    const ratio = maxEdge / Math.max(image.width, image.height);
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(image.width * ratio));
    canvas.height = Math.max(1, Math.round(image.height * ratio));
    canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);
    return await imageBlob(canvas);
  } finally {
    image.close();
  }
}
