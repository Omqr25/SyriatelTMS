import { beforeEach, describe, expect, it, vi } from 'vitest';
import api from './axios';
import {
  getCertificateBackground,
  getCertificateFile,
  getCertificateProof,
} from './certificateApi';

vi.mock('./axios', () => ({
  default: {
    get: vi.fn(),
    post: vi.fn(),
  },
}));

function readBlobText(blob) {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(reader.result);
    reader.onerror = () => reject(reader.error);
    reader.readAsText(blob);
  });
}

describe('certificateApi JSON file delivery', () => {
  const samplePdf = '%PDF-1.4\n1 0 obj\n<<>>\nendobj\n';
  const encodedPdf = btoa(samplePdf);

  beforeEach(() => {
    vi.clearAllMocks();
    vi.stubGlobal('localStorage', { getItem: () => 'en' });
  });

  it('requests draft and stored template backgrounds as JSON without blob responseType', async () => {
    const signal = new AbortController().signal;
    api.post.mockResolvedValueOnce({ data: { content: encodedPdf, mime_type: 'application/pdf' } });
    const draftBlob = await getCertificateBackground({ token: 'draft-token', mime: 'application/pdf' }, signal);

    expect(api.post).toHaveBeenCalledWith(
      'certificates/templates/draft-background',
      { background_token: 'draft-token' },
      expect.objectContaining({
        params: { format: 'json' },
        signal,
        headers: { 'Accept-Language': 'en' },
      }),
    );
    expect(api.post.mock.calls[0][2].responseType).toBeUndefined();
    expect(draftBlob.type).toBe('application/pdf');
    expect(await readBlobText(draftBlob)).toBe(samplePdf);

    api.get.mockResolvedValueOnce({ data: { content: encodedPdf, mime_type: 'application/pdf' } });
    const storedBlob = await getCertificateBackground({ version: 12, mime: 'application/pdf' }, signal);

    expect(api.get).toHaveBeenCalledWith(
      'certificates/templates/versions/12/background',
      expect.objectContaining({
        params: { format: 'json' },
        signal,
        headers: { 'Accept-Language': 'en' },
      }),
    );
    expect(api.get.mock.calls[0][1].responseType).toBeUndefined();
    expect(await readBlobText(storedBlob)).toBe(samplePdf);
  });

  it('requests template proof and issued certificates as JSON and preserves filename', async () => {
    api.post.mockResolvedValueOnce({
      data: { content: encodedPdf, mime_type: 'application/pdf', filename: 'certificate-proof.pdf' },
    });
    const proofBlob = await getCertificateProof({ background_token: 't', configuration: {}, sample: 'short' });

    expect(api.post).toHaveBeenCalledWith(
      'certificates/templates/proof',
      { background_token: 't', configuration: {}, sample: 'short' },
      expect.objectContaining({ params: { format: 'json' } }),
    );
    expect(proofBlob.type).toBe('application/pdf');
    expect(await readBlobText(proofBlob)).toBe(samplePdf);

    api.get.mockResolvedValueOnce({
      data: { content: encodedPdf, mime_type: 'application/pdf', filename: 'Nora-Vale.pdf' },
    });
    const file = await getCertificateFile(42, true);

    expect(api.get).toHaveBeenCalledWith('certificates/42/download', { params: { format: 'json' } });
    expect(file.filename).toBe('Nora-Vale.pdf');
    expect(await readBlobText(file.blob)).toBe(samplePdf);
  });
});
