import { useEffect, useRef, useState } from 'react';
import { Eye, FileText } from 'lucide-react';
import { getCertificateBackground, getCertificateTemplate } from '../../../Api/certificateApi';
import CertificateCanvas from './CertificateCanvas';
import { certificateAssets, loadCertificateFonts, thumbnailImage } from './previewAssets';
import styles from './Templates.module.css';

export default function TemplateThumbnail({ item, cache, disabled, onClick, t }) {
  const button = useRef(null);
  const [preview, setPreview] = useState(null);
  const { id, version_id: version } = item;

  useEffect(() => {
    if (!version) return;
    const controller = new AbortController();
    const { signal } = controller;
    let url;
    let observer;

    async function load() {
      let thumbnail = cache.get(version);
      if (!thumbnail) {
        const { version_id, configuration, mime } = await getCertificateTemplate(id, signal);
        if (version_id !== version || !configuration?.page) return;
        const { page, boxes } = configuration;
        const assets = boxes.length ? await certificateAssets() : null;
        const blob = await getCertificateBackground({ version }, signal);
        const image = await thumbnailImage(blob, mime, signal);
        if (assets && !signal.aborted) {
          await loadCertificateFonts([...new Set(boxes.map(box => box.font))], assets.fonts);
        }
        signal.throwIfAborted();
        thumbnail = { page, boxes, assets, image };
        if (cache.size >= 24) cache.delete(cache.keys().next().value);
        cache.set(version, thumbnail);
      }
      if (!signal.aborted) {
        url = URL.createObjectURL(thumbnail.image);
        setPreview({ ...thumbnail, url });
      }
    }

    function start() {
      observer?.disconnect();
      // A failed thumbnail leaves the existing full preview available.
      void load().catch(() => {});
    }

    if (cache.has(version) || typeof IntersectionObserver === 'undefined') start();
    else {
      observer = new IntersectionObserver(entries => {
        if (entries.some(entry => entry.isIntersecting)) start();
      });
      observer.observe(button.current);
    }
    return () => {
      controller.abort();
      observer?.disconnect();
      if (url) URL.revokeObjectURL(url);
    };
  }, [cache, id, version]);

  return <button type="button" ref={button} className={styles.thumbnail} disabled={disabled}
    onClick={onClick} aria-label={t('previewCard', { name: item.name })}>
    <span className={styles.thumbnailContent} aria-hidden="true">
      {preview ? <CertificateCanvas page={preview.page} boxes={preview.boxes} assets={preview.assets}
        background={preview.url} sample="short" zoom={100} editable={false} thumbnail t={t} />
        : <FileText size={28} />}
    </span>
    <span className={styles.thumbnailEye} aria-hidden="true"><Eye size={21} /></span>
  </button>;
}
