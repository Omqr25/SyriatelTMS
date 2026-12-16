import { requestHeaders } from "../requestHeaders";
import { apiBase } from "../apiBase";
import { useCallback, useEffect, useRef, useState } from "react";
import { ChevronLeft, ChevronRight, Expand, Images, Pause, Play, X } from "lucide-react";
import { useTranslation } from "react-i18next";
import styles from "./Gallery.module.css";


function imageUrl(photo) {
  return apiBase + "/gallery/" + photo.id + "/image?v=" + encodeURIComponent(photo.image_version);
}

function Lightbox({ photo, onClose }) {
  const { t } = useTranslation();
  const dialog = useRef(null);

  useEffect(() => {
    const element = dialog.current;
    if (!element.open) element.showModal();
  }, []);

  return (
    <dialog ref={dialog} className={styles.lightbox} aria-labelledby="gallery-photo-title" onClose={onClose}>
      <div className={styles.lightboxHeader}>
        <h2 id="gallery-photo-title" dir="auto">{photo.title}</h2>
        <button type="button" onClick={() => dialog.current.close()} aria-label={t("gallery.close")}>
          <X size={22} aria-hidden="true" />
        </button>
      </div>
      <img className={styles.fullImage} src={imageUrl(photo)} alt={photo.title} />
      {photo.description && <p dir="auto">{photo.description}</p>}
    </dialog>
  );
}

const SLIDE_MS = 7000;

function Slideshow({ photos }) {
  const { t, i18n } = useTranslation();
  const rtl = i18n.dir() === "rtl";
  // Keep the track moving through wraparound without changing the selection when photos are appended.
  const [{ position, active }, setSlide] = useState({ position: 0, active: 0 });
  const [playing, setPlaying] = useState(() => !matchMedia("(prefers-reduced-motion: reduce)").matches);
  const [expanded, setExpanded] = useState(false);
  const [visible, setVisible] = useState(!document.hidden);
  const touch = useRef(null);
  const strip = useRef(null);
  const count = photos.length;
  const multiple = count > 1;
  const photo = photos[active];
  const running = playing && multiple && visible && !expanded;

  useEffect(() => {
    const motion = matchMedia("(prefers-reduced-motion: reduce)");
    const stop = () => setPlaying(false);
    const change = () => setVisible(!document.hidden);
    motion.addEventListener("change", stop);
    document.addEventListener("visibilitychange", change);
    return () => {
      document.removeEventListener("visibilitychange", change);
      motion.removeEventListener("change", stop);
    };
  }, []);

  const advance = useCallback(step => {
    setSlide(current => ({
      position: current.position + step,
      active: (current.active + step + count) % count,
    }));
  }, [count]);

  useEffect(() => {
    if (!running) return;
    const timer = setTimeout(() => advance(1), SLIDE_MS);
    return () => clearTimeout(timer);
  }, [running, position, advance]);

  useEffect(() => {
    const rail = strip.current;
    if (!rail) return;
    const selected = rail.children[active].getBoundingClientRect();
    const bounds = rail.getBoundingClientRect();
    rail.scrollBy({ left: selected.left + selected.width / 2 - bounds.left - bounds.width / 2 });
  }, [active, rtl, count]);

  function move(step) {
    setPlaying(false);
    advance(step);
  }

  function handleKeys(event) {
    if (!multiple || !["ArrowLeft", "ArrowRight"].includes(event.key)) return;
    event.preventDefault();
    move((event.key === "ArrowRight") !== rtl ? 1 : -1);
  }

  return (
    <div role="group" aria-label={t("gallery.title")} onKeyDown={handleKeys}>
      <div className={styles.stage} data-running={running} style={{ "--duration": SLIDE_MS + "ms" }}
        onTouchStart={event => { touch.current = event.touches[0]; }}
        onTouchEnd={event => {
          if (!multiple || !touch.current) return;
          const dx = event.changedTouches[0].clientX - touch.current.clientX;
          const dy = event.changedTouches[0].clientY - touch.current.clientY;
          if (Math.abs(dx) > Math.max(45, Math.abs(dy))) move((dx < 0) !== rtl ? 1 : -1);
          touch.current = null;
        }}>
        {(multiple ? [-2, -1, 0, 1, 2] : [0]).map(offset => {
          const item = photos[(active + offset + count) % count];
          return (
            <div key={position + offset} className={styles.slide} aria-hidden="true"
              data-current={offset === 0} style={{ "--slot": rtl ? -offset : offset }}>
              <img src={imageUrl(item)} alt="" decoding="async"
                fetchPriority={offset === 0 ? "high" : "low"}
                onLoad={event => {
                  const image = event.currentTarget;
                  image.classList.toggle(styles.portrait, image.naturalHeight > image.naturalWidth);
                }} />
            </div>
          );
        })}
        <button className={styles.expand} type="button" onClick={() => setExpanded(true)}
          aria-label={t("gallery.view", { title: photo.title })}>
          <span><Expand size={18} aria-hidden="true" /></span>
        </button>
        <div className={styles.caption} aria-live={running ? "off" : "polite"}>
          <div key={photo.id}>
            <h2 dir="auto">{photo.title}</h2>
            {photo.description && <p dir="auto">{photo.description}</p>}
          </div>
        </div>
        {multiple && <>
          <button type="button" className={styles.play} onClick={() => setPlaying(!playing)}
            aria-label={t(playing ? "gallery.pause" : "gallery.play")}>
            {running && (
              <svg key={position} className={styles.progress} viewBox="0 0 44 44" aria-hidden="true">
                <circle cx="22" cy="22" r="21" pathLength="1" />
              </svg>
            )}
            {playing ? <Pause size={16} fill="currentColor" /> : <Play size={16} fill="currentColor" />}
          </button>
          <button type="button" className={styles.prev} onClick={() => move(-1)} aria-label={t("gallery.prev")}>
            <ChevronLeft />
          </button>
          <button type="button" className={styles.next} onClick={() => move(1)} aria-label={t("gallery.next")}>
            <ChevronRight />
          </button>
          <span className={styles.counter} dir="ltr">
            {String(active + 1).padStart(2, "0")} <span>/</span> {String(count).padStart(2, "0")}
          </span>
        </>}
      </div>
      {multiple && (
        <div className={styles.strip} ref={strip}>
          {photos.map((item, index) => (
            <button key={item.id} type="button" aria-current={index === active ? "true" : undefined}
              aria-label={t("gallery.select", { number: index + 1, title: item.title })}
              onClick={() => move(index - active)}>
              <img src={imageUrl(item)} alt="" loading="lazy" />
            </button>
          ))}
        </div>
      )}
      {expanded && <Lightbox photo={photo} onClose={() => setExpanded(false)} />}
    </div>
  );
}

export default function Gallery() {
  const { t } = useTranslation();
  const [photos, setPhotos] = useState([]);
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [retry, setRetry] = useState(0);
  const [loading, setLoading] = useState(true);
  const [failed, setFailed] = useState(false);

  useEffect(() => {
    const controller = new AbortController();
    setLoading(true);
    setFailed(false);
    fetch(apiBase + "/gallery?page=" + page, {
      signal: controller.signal,
      headers: { ...requestHeaders(), Accept: "application/json" },
    })
      .then(response => {
        if (!response.ok) throw new Error("Gallery request failed");
        return response.json();
      })
      .then(result => {
        if (controller.signal.aborted) return;
        setLastPage(result.last_page);
        setPhotos(previous => page === 1
          ? result.data
          : [...new Map([...previous, ...result.data].map(photo => [photo.id, photo])).values()]);
      })
      .catch(() => { if (!controller.signal.aborted) setFailed(true); })
      .finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [page, retry]);

  return (
    <section className={styles.page} aria-labelledby="gallery-heading">
      <header className={styles.heading}>
        <span className={styles.kicker}>{t("gallery.title")}</span>
        <h1 id="gallery-heading">{t("gallery.heading")} <em>{t("gallery.accent")}</em></h1>
        <p>{t("gallery.intro")}</p>
      </header>
      {photos.length > 0 && <Slideshow photos={photos} />}
      {failed ? (
        <div className={styles.message} role="alert">
          <p>{t("gallery.failed")}</p>
          <button className={styles.secondary} onClick={() => setRetry(value => value + 1)}>{t("gallery.retry")}</button>
        </div>
      ) : loading ? (
        <p className={styles.message} role="status">{t("gallery.loading")}</p>
      ) : photos.length === 0 ? (
        <div className={styles.empty}>
          <Images size={30} aria-hidden="true" />
          <h2>{t("gallery.empty")}</h2>
          <p>{t("gallery.emptyHint")}</p>
        </div>
      ) : page < lastPage && (
        <div className={styles.message}>
          <button className={styles.secondary} onClick={() => { setLoading(true); setPage(value => value + 1); }}>{t("gallery.more")}</button>
        </div>
      )}
    </section>
  );
}
