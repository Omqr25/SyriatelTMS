import { useEffect, useRef, useState } from "react";
import { createPortal } from "react-dom";
import L from "leaflet";
import "leaflet/dist/leaflet.css";
import markerIcon2x from "leaflet/dist/images/marker-icon-2x.png";
import markerIcon from "leaflet/dist/images/marker-icon.png";
import markerShadow from "leaflet/dist/images/marker-shadow.png";
import { Check, LocateFixed, MapPin } from "lucide-react";
import { useTranslation } from "react-i18next";
import Button from "../../../components/ui/Button";
import Modal from "../../../components/ui/Modal";
import styles from "./ScheduleInterviewModal.module.css";

const DEFAULT_LATITUDE = 33.43969;
const DEFAULT_LONGITUDE = 36.26045;

const pinIcon = L.icon({
  iconUrl: markerIcon,
  iconRetinaUrl: markerIcon2x,
  shadowUrl: markerShadow,
  iconSize: [25, 41],
  iconAnchor: [12, 41],
  popupAnchor: [1, -34],
  shadowSize: [41, 41],
});

function roundCoord(value) {
  return Number(value.toFixed(7));
}

export default function InterviewLocationMap({
  latitude,
  longitude,
  onChange,
  onClose,
  disabled = false,
}) {
  const { t } = useTranslation("hr");
  const containerRef = useRef(null);
  const mapRef = useRef(null);
  const markerRef = useRef(null);
  const onChangeRef = useRef(onChange);
  const disabledRef = useRef(disabled);
  const userMovedRef = useRef(false);
  const [locating, setLocating] = useState(false);
  const [geoError, setGeoError] = useState("");

  onChangeRef.current = onChange;
  disabledRef.current = disabled;

  useEffect(() => {
    const element = containerRef.current;
    if (!element) return undefined;

    let cancelled = false;
    const hasInitial = latitude != null && longitude != null;
    const startLat = hasInitial ? Number(latitude) : DEFAULT_LATITUDE;
    const startLng = hasInitial ? Number(longitude) : DEFAULT_LONGITUDE;

    const map = L.map(element).setView([startLat, startLng], hasInitial ? 16 : 14);
    L.tileLayer("https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png", {
      maxZoom: 19,
      attribution: "&copy; OpenStreetMap contributors",
    }).addTo(map);

    const marker = L.marker([startLat, startLng], {
      draggable: !disabledRef.current,
      icon: pinIcon,
    }).addTo(map);

    mapRef.current = map;
    markerRef.current = marker;

    function sync(lat, lng) {
      onChangeRef.current?.({ latitude: roundCoord(lat), longitude: roundCoord(lng) });
    }

    if (!hasInitial) {
      sync(startLat, startLng);
      if (typeof navigator !== "undefined" && navigator.geolocation) {
        setLocating(true);
        navigator.geolocation.getCurrentPosition(
          (position) => {
            if (cancelled) return;
            setLocating(false);
            setGeoError("");
            if (userMovedRef.current) return;
            const nextLat = position.coords.latitude;
            const nextLng = position.coords.longitude;
            map.setView([nextLat, nextLng], 16);
            marker.setLatLng([nextLat, nextLng]);
            sync(nextLat, nextLng);
          },
          () => {
            if (cancelled) return;
            setLocating(false);
          },
          { enableHighAccuracy: true, timeout: 8000 },
        );
      }
    }

    map.on("click", (event) => {
      if (disabledRef.current) return;
      userMovedRef.current = true;
      setGeoError("");
      marker.setLatLng(event.latlng);
      sync(event.latlng.lat, event.latlng.lng);
    });

    marker.on("dragend", () => {
      if (disabledRef.current) return;
      userMovedRef.current = true;
      setGeoError("");
      const pos = marker.getLatLng();
      sync(pos.lat, pos.lng);
    });

    function invalidate() {
      if (!cancelled) map.invalidateSize();
    }

    const frameId = typeof window.requestAnimationFrame === "function"
      ? window.requestAnimationFrame(invalidate)
      : null;
    const resizeTimer = window.setTimeout(invalidate, 0);
    const settleTimer = window.setTimeout(invalidate, 180);
    const resizeObserver = typeof ResizeObserver !== "undefined"
      ? new ResizeObserver(invalidate)
      : null;
    resizeObserver?.observe(element);
    window.addEventListener("resize", invalidate);

    return () => {
      cancelled = true;
      if (frameId != null && typeof window.cancelAnimationFrame === "function") {
        window.cancelAnimationFrame(frameId);
      }
      window.clearTimeout(resizeTimer);
      window.clearTimeout(settleTimer);
      resizeObserver?.disconnect();
      window.removeEventListener("resize", invalidate);
      map.remove();
      mapRef.current = null;
      markerRef.current = null;
    };
  }, []);

  useEffect(() => {
    const marker = markerRef.current;
    if (!marker?.dragging) return;
    if (disabled) marker.dragging.disable();
    else marker.dragging.enable();
  }, [disabled]);

  function handleLocateMe() {
    if (disabled || typeof navigator === "undefined" || !navigator.geolocation) {
      setGeoError(t("applicants.locationUnavailable"));
      return;
    }
    setLocating(true);
    setGeoError("");
    navigator.geolocation.getCurrentPosition(
      (position) => {
        setLocating(false);
        const nextLat = position.coords.latitude;
        const nextLng = position.coords.longitude;
        userMovedRef.current = true;
        mapRef.current?.setView([nextLat, nextLng], 16);
        markerRef.current?.setLatLng([nextLat, nextLng]);
        onChangeRef.current?.({ latitude: roundCoord(nextLat), longitude: roundCoord(nextLng) });
      },
      () => {
        setLocating(false);
        setGeoError(t("applicants.locationUnavailable"));
      },
      { enableHighAccuracy: true, timeout: 8000 },
    );
  }

  const displayLat = (latitude != null ? Number(latitude) : DEFAULT_LATITUDE).toFixed(5);
  const displayLng = (longitude != null ? Number(longitude) : DEFAULT_LONGITUDE).toFixed(5);

  const content = (
    <Modal
      legacyLayout
      title={t("applicants.mapPickerTitle")}
      onClose={onClose}
      onBackdropClick={onClose}
      zIndex={70}
      overlayClassName={styles.mapModalOverlay}
      dialogClassName={styles.mapModalDialog}
    >
      <div className={styles.mapPanel}>
        <div className={styles.mapToolbar}>
          <p className={styles.mapHint}>{locating ? t("applicants.locating") : t("applicants.mapHint")}</p>
          <button
            type="button"
            className={styles.mapButton}
            onClick={handleLocateMe}
            disabled={disabled || locating}
          >
            <LocateFixed size={15} aria-hidden="true" />
            <span>{t("applicants.useCurrentLocation")}</span>
          </button>
        </div>
        {geoError && <p className={styles.mapGeoError} role="status">{geoError}</p>}
        <div
          ref={containerRef}
          className={styles.mapCanvas}
          aria-label={t("applicants.mapHint")}
        />
        <div className={styles.mapFooter}>
          <div className={styles.mapCoordsDisplay} aria-live="polite">
            <MapPin size={15} aria-hidden="true" />
            <span className={styles.mapCoordsLabel}>{t("applicants.coordinatesLabel")}:</span>
            <span dir="ltr" className={styles.mapCoordValue}>{displayLat}</span>
            <span aria-hidden="true">·</span>
            <span dir="ltr" className={styles.mapCoordValue}>{displayLng}</span>
          </div>
          <div className={styles.mapFooterActions}>
            <Button type="button" variant="secondary" onClick={onClose}>
              {t("applicants.closeMap")}
            </Button>
            <Button
              type="button"
              variant="primary"
              icon={Check}
              onClick={onClose}
              disabled={disabled}
            >
              {t("applicants.confirmLocation")}
            </Button>
          </div>
        </div>
      </div>
    </Modal>
  );

  return typeof document !== "undefined" ? createPortal(content, document.body) : content;
}
