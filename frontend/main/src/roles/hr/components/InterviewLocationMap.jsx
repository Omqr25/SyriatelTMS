import { useEffect, useRef, useState } from "react";
import L from "leaflet";
import "leaflet/dist/leaflet.css";
import markerIcon2x from "leaflet/dist/images/marker-icon-2x.png";
import markerIcon from "leaflet/dist/images/marker-icon.png";
import markerShadow from "leaflet/dist/images/marker-shadow.png";
import { LocateFixed } from "lucide-react";
import { useTranslation } from "react-i18next";
import styles from "./ScheduleInterviewModal.module.css";

const DEFAULT_LATITUDE = 33.5138;
const DEFAULT_LONGITUDE = 36.2765;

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

export default function InterviewLocationMap({ latitude, longitude, onChange, disabled = false }) {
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

    const resizeTimer = window.setTimeout(() => {
      if (!cancelled) map.invalidateSize();
    }, 0);

    return () => {
      cancelled = true;
      window.clearTimeout(resizeTimer);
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

  return (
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
    </div>
  );
}
