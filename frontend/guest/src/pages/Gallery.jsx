import { requestHeaders } from "../requestHeaders";
import { apiBase } from "../apiBase";
import { useCallback, useEffect, useRef, useState } from "react";
import { ChevronLeft, ChevronRight, Expand, Images, Pause, Play, X } from "lucide-react";
import { useTranslation } from "react-i18next";
import { Link } from "react-router-dom";
import YearPicker from "./GalleryYearPicker";
import styles from "./Gallery.module.css";


function imageUrl(photo) {
  return apiBase + "/gallery/" + photo.id + "/image?v=" + encodeURIComponent(photo.image_version);
}

function PhotoImage({ photo, ...props }) {
  const { t } = useTranslation();
  const [failed, setFailed] = useState(false);
  return failed ? (
    <span className={styles.imageFallback} role={props.alt ? "img" : undefined}
      aria-label={props.alt ? t("gallery.imageUnavailable") : undefined}>
      <Images aria-hidden="true" size={22} />
    </span>
  ) : <img {...props} src={imageUrl(photo)} onError={() => setFailed(true)} />;
}

async function fetchPhotos(params, signal) {
  const response = await fetch(apiBase + "/gallery?" + new URLSearchParams(params), {
    signal,
    headers: { ...requestHeaders(), Accept: "application/json" },
  });
  if (!response.ok) throw new Error("Gallery request failed");
  return response.json();
}

function GalleryHeading({ preview = false }) {
  const { t } = useTranslation();
  const Heading = preview ? "h2" : "h1";
  return (
    <header className={styles.heading}>
      <span className={styles.kicker}>{t("gallery.title")}</span>
      <Heading id={preview ? "gallery-preview-heading" : "gallery-heading"}>
        {t("gallery.heading")} <em>{t("gallery.accent")}</em>
      </Heading>
      <p>{t("gallery.intro")}</p>
    </header>
  );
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
      <PhotoImage className={styles.fullImage} photo={photo} alt={photo.title} />
      {photo.description && <p dir="auto">{photo.description}</p>}
    </dialog>
  );
}

const SLIDE_MS = 7000;

function Slideshow({ photos, preview = false }) {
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
  const slots = !multiple ? [0] : preview ? (count === 2 ? [-1, 0] : [-1, 0, 1]) : [-2, -1, 0, 1, 2];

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
      <div className={preview ? `${styles.stage} ${styles.previewStage}` : styles.stage} data-running={running} style={{ "--duration": SLIDE_MS + "ms" }}
        onTouchStart={event => { touch.current = event.touches[0]; }}
        onTouchEnd={event => {
          if (!multiple || !touch.current) return;
          const dx = event.changedTouches[0].clientX - touch.current.clientX;
          const dy = event.changedTouches[0].clientY - touch.current.clientY;
          if (Math.abs(dx) > Math.max(45, Math.abs(dy))) move((dx < 0) !== rtl ? 1 : -1);
          touch.current = null;
        }}>
        {slots.map(offset => {
          const item = photos[(active + offset + count) % count];
          return (
            <div key={preview ? item.id : `${position + offset}-${item.id}`} className={styles.slide} aria-hidden={preview && offset === 0 ? undefined : true}
              data-current={offset === 0} style={{ "--slot": rtl ? -offset : offset }}>
              <PhotoImage photo={item} alt={preview ? item.title : ""} decoding="async"
                loading={preview || Math.abs(offset) > 1 ? "lazy" : undefined}
                fetchPriority={!preview && offset === 0 ? "high" : "low"}
                onLoad={event => {
                  const image = event.currentTarget;
                  image.classList.toggle(styles.portrait, image.naturalHeight > image.naturalWidth);
                }} />
            </div>
          );
        })}
        {!preview && <>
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
        </>}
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
          {!preview && <span className={styles.counter} dir="ltr">
            {String(active + 1).padStart(2, "0")} <span>/</span> {String(count).padStart(2, "0")}
          </span>}
        </>}
      </div>
      {!preview && multiple && (
        <div className={styles.strip} ref={strip}>
          {photos.map((item, index) => (
            <button key={item.id} type="button" aria-current={index === active ? "true" : undefined}
              aria-label={t("gallery.select", { number: index + 1, title: item.title })}
              onClick={() => move(index - active)}>
              <PhotoImage photo={item} alt="" loading="lazy" />
            </button>
          ))}
        </div>
      )}
      {expanded && <Lightbox photo={photo} onClose={() => setExpanded(false)} />}
    </div>
  );
}

function GalleryResults({ year, clearYear }) {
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
    fetchPhotos(year ? { year, page } : { page }, controller.signal)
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
  }, [year, page, retry]);

  return (
    <>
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
          <h2>{t(year ? "gallery.emptyYear" : "gallery.empty")}</h2>
          {year ? <button className={styles.secondary} onClick={clearYear}>{t("gallery.allYears")}</button>
            : <p>{t("gallery.emptyHint")}</p>}
        </div>
      ) : page < lastPage && (
        <div className={styles.message}>
          <button className={styles.secondary} onClick={() => { setLoading(true); setPage(value => value + 1); }}>{t("gallery.more")}</button>
        </div>
      )}
    </>
  );
}

export default function Gallery() {
  const [year, setYear] = useState("");
  return (
    <section className={styles.page} aria-labelledby="gallery-heading">
      <GalleryHeading />
      <YearPicker value={year} onChange={setYear} />
      <GalleryResults key={year} year={year} clearYear={() => setYear("")} />
    </section>
  );
}

export function GalleryPreview() {
  const { t } = useTranslation();
  const [photos, setPhotos] = useState(null);
  const [failed, setFailed] = useState(false);
  const [retry, setRetry] = useState(0);

  useEffect(() => {
    const controller = new AbortController();
    fetchPhotos({ per_page: 3 }, controller.signal)
      .then(result => { if (!controller.signal.aborted) setPhotos(result.data); })
      .catch(() => { if (!controller.signal.aborted) setFailed(true); });
    return () => controller.abort();
  }, [retry]);

  return (
    <section className={styles.preview} aria-labelledby="gallery-preview-heading">
      <GalleryHeading preview />
      {photos?.length ? <Slideshow photos={photos} preview /> : (
        <div className={styles.previewStatus}>
          {failed ? (
            <div role="alert">
              <p>{t("gallery.failed")}</p>
              <button className={styles.secondary} onClick={() => { setFailed(false); setRetry(value => value + 1); }}>
                {t("gallery.retry")}
              </button>
            </div>
          ) : <p role="status">{t(photos ? "gallery.empty" : "gallery.loading")}</p>}
        </div>
      )}
      <Link to="/gallery" className={styles.viewAll}>{t("gallery.viewAll")}</Link>
    </section>
  );
}
