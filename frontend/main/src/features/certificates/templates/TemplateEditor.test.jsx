import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import TemplateEditor from './TemplateEditor';
import { getCertificateBackground, saveCertificateTemplate, uploadCertificateBackground } from '../../../Api/certificateApi';
import { backgroundImage, certificateAssets, loadCertificateFonts } from './previewAssets';

const { stableTranslate } = vi.hoisted(() => ({ stableTranslate: key => key }));
vi.mock('react-i18next', () => ({ useTranslation: () => ({ t: stableTranslate, i18n: { language: 'en', dir: () => 'ltr' } }) }));
vi.mock('../../../Api/certificateApi', () => ({
  uploadCertificateBackground: vi.fn(),
  getCertificateBackground: vi.fn(),
  saveCertificateTemplate: vi.fn(),
  getCertificateProof: vi.fn(),
}));
vi.mock('./previewAssets', () => ({
  certificateAssets: vi.fn(),
  loadCertificateFonts: vi.fn(),
  backgroundImage: vi.fn(),
  certificateFont: (family, style, hash) => `certificate-${family}-${style}-${hash.slice(0, 8)}`,
}));

describe('TemplateEditor PDF background preview', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    certificateAssets.mockResolvedValue({
      fonts: { sans: { R: { sha256: '1234567890' } } },
      samples: { short: {}, long: {} },
      placeholders: ['trainee_name'],
    });
    loadCertificateFonts.mockResolvedValue();
    vi.stubGlobal('URL', {
      createObjectURL: vi.fn(() => 'blob:rendered-preview'),
      revokeObjectURL: vi.fn(),
    });
  });

  afterEach(cleanup);

  it('explains why saving requires a background without submitting an incomplete template', async () => {
    render(<TemplateEditor template={null} mode="create" guard={{ current: null }} onClose={vi.fn()} onSaved={vi.fn()} />);
    fireEvent.change(screen.getByLabelText('name'), { target: { value: 'Example certificate' } });
    fireEvent.click(screen.getByRole('button', { name: 'save' }));
    expect(await screen.findByText('backgroundRequired')).toBeTruthy();
    expect(saveCertificateTemplate).not.toHaveBeenCalled();
  });

  it('renders the rasterized PDF background image on the canvas after upload', async () => {
    const uploadedPdf = new File(['%PDF-1.4'], 'template.pdf', { type: 'application/pdf' });
    const draftBlob = new Blob(['%PDF-1.4 normalized'], { type: 'application/pdf' });
    const renderedPng = new Blob(['png'], { type: 'image/png' });

    uploadCertificateBackground.mockResolvedValueOnce({
      token: 'draft-token',
      page: { width: 210, height: 297 },
      mime: 'application/pdf',
    });
    getCertificateBackground.mockResolvedValueOnce(draftBlob);
    backgroundImage.mockResolvedValueOnce(renderedPng);

    render(<TemplateEditor template={null} mode="create" guard={{ current: null }} onClose={vi.fn()} onSaved={vi.fn()} />);

    const fileInput = await screen.findByLabelText('background', { selector: 'input' });
    fireEvent.change(fileInput, { target: { files: [uploadedPdf] } });

    await waitFor(() => {
      expect(getCertificateBackground).toHaveBeenCalledWith(
        { token: 'draft-token', mime: 'application/pdf' },
        expect.any(AbortSignal),
      );
    });
    expect(backgroundImage).toHaveBeenCalledWith(draftBlob, 'application/pdf', expect.any(AbortSignal));

    const canvas = await screen.findByTestId('certificate-canvas');
    const image = canvas.querySelector('image');
    expect(image).toBeTruthy();
    expect(image.getAttribute('href')).toBe('blob:rendered-preview');
  });

  it('shows an error instead of a blank white canvas when loading the background fails', async () => {
    const uploadedPdf = new File(['%PDF-1.4'], 'template.pdf', { type: 'application/pdf' });

    uploadCertificateBackground.mockResolvedValueOnce({
      token: 'draft-token',
      page: { width: 210, height: 297 },
      mime: 'application/pdf',
    });
    getCertificateBackground.mockRejectedValueOnce(new Error('Network error'));

    render(<TemplateEditor template={null} mode="create" guard={{ current: null }} onClose={vi.fn()} onSaved={vi.fn()} />);

    const fileInput = await screen.findByLabelText('background', { selector: 'input' });
    fireEvent.change(fileInput, { target: { files: [uploadedPdf] } });

    const alert = await screen.findByRole('alert');
    expect(alert.textContent).toBe('previewFailed');
    expect(screen.queryByTestId('certificate-canvas')).toBeNull();
  });
});
