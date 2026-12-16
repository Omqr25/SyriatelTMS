import { useEffect, useId, useRef, useState } from "react";
import { CalendarCheck, Hourglass, Map, MapPin, X } from "lucide-react";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import { createInterviewApi, rescheduleInterviewApi } from "../../../Api/HrApi/interviewApi";
import Button from "../../../components/ui/Button";
import { Input } from "../../../components/ui/Field";
import GuardedFormModal from "../../../components/ui/GuardedFormModal";
import InterviewListbox from "./InterviewListbox";
import InterviewLocationMap from "./InterviewLocationMap";
import styles from "./ScheduleInterviewModal.module.css";

const DURATIONS = [15, 30, 45, 60, 90, 120, 150, 180];
const FIELD_NAMES = ["trainer_id", "date", "time", "duration_minutes", "location", "latitude", "longitude"];
const OPENING_TIME = "08:30";
const LAST_START_TIME = "15:00";
const damascusClock = new Intl.DateTimeFormat("en-GB", {
  timeZone: "Asia/Damascus", year: "numeric", month: "2-digit", day: "2-digit",
  hour: "2-digit", minute: "2-digit", hourCycle: "h23",
});

function schedulingClock() {
  const now = new Date();
  const parts = (date) => Object.fromEntries(damascusClock.formatToParts(date).map(({ type, value }) => [type, value]));
  const today = parts(now);
  const next = parts(new Date(now.getTime() + 60_000));
  const date = `${today.year}-${today.month}-${today.day}`;
  const tomorrowAtNextMinute = today.day !== next.day;
  const nextStart = tomorrowAtNextMinute ? "23:59" : `${next.hour}:${next.minute}`;
  return { date, minTimeToday: nextStart > OPENING_TIME ? nextStart : OPENING_TIME };
}

function validationKeys(values, clock) {
  const date = new Date(`${values.date}T00:00:00Z`);
  const validDate = /^[1-9]\d{3}-\d{2}-\d{2}$/.test(values.date)
    && Number.isFinite(date.getTime()) && date.toISOString().slice(0, 10) === values.date;
  const weekday = date.getUTCDay();
  const validTime = /^(?:[01]\d|2[0-3]):[0-5]\d$/.test(values.time);
  const outsideHours = values.time < OPENING_TIME || values.time > LAST_START_TIME;
  const pastTime = values.date === clock.date && values.time < clock.minTimeToday;
  const hasLat = values.latitude != null;
  const hasLng = values.longitude != null;
  const invalidCoords = hasLat !== hasLng
    || (hasLat && (values.latitude < -90 || values.latitude > 90))
    || (hasLng && (values.longitude < -180 || values.longitude > 180));
  return {
    trainer_id: !values.trainer_id ? "supervisor" : null,
    date: !validDate ? "date" : values.date < clock.date ? "pastDate"
      : weekday === 5 || weekday === 6 ? "nonWorkingDay" : null,
    time: !validTime ? "time" : outsideHours ? "outsideHours" : pastTime ? "pastTime" : null,
    duration_minutes: !Number.isInteger(values.duration_minutes) || values.duration_minutes < 15 || values.duration_minutes > 180 ? "duration" : null,
    location: !values.location.trim() ? "location" : values.location.length > 255 ? "locationLength" : null,
    latitude: invalidCoords ? "coordinates" : null,
    longitude: invalidCoords ? "coordinates" : null,
  };
}

function AppointmentSummary({ date, time, duration, name, locale }) {
  // Format Damascus wall-clock fields consistently regardless of the browser's timezone.
  const start = new Date(`${date}T${time}:00Z`);
  const end = new Date(start.getTime() + duration * 60_000);
  const dateLabel = new Intl.DateTimeFormat(locale, {
    weekday: "long", month: "short", day: "numeric", timeZone: "UTC",
  }).format(start);
  const clock = new Intl.DateTimeFormat(locale, {
    hour: "numeric", minute: "2-digit", hour12: true, timeZone: "UTC",
  });
  const timeRange = clock.formatRange(start, end);
  return (
    <div className={styles.summary}>
      <CalendarCheck size={19} aria-hidden="true" />
      <p><bdi>{dateLabel}</bdi> · <bdi>{timeRange}</bdi> · <bdi>{name}</bdi></p>
    </div>
  );
}

export default function ScheduleInterviewModal({ applicant, appointment, onClose, update }) {
  const { t, i18n } = useTranslation("hr");
  const prefix = useId();
  const submitting = useRef(false);
  const supervisors = (Array.isArray(applicant.supervisors) ? applicant.supervisors : [applicant.supervisors])
    .filter((supervisor) => supervisor?.id != null && supervisor.name)
    .map((supervisor) => ({
      value: String(supervisor.id),
      label: supervisor.name,
      detail: supervisor.specialty || supervisor.department?.name,
      initials: supervisor.name.trim().split(/\s+/).slice(0, 2).map((part) => Array.from(part)[0]).join("").toLocaleUpperCase(),
    }));
  const [initialValues] = useState(() => ({
    trainer_id: supervisors.length === 1 ? supervisors[0].value : "",
    date: appointment?.starts_at.slice(0, 10) ?? "",
    time: appointment?.starts_at.slice(11, 16) ?? "",
    duration_minutes: appointment?.duration_minutes ?? 30,
    location: appointment?.location ?? t("applicants.defaultLocation").trim(),
    latitude: appointment?.latitude ?? null,
    longitude: appointment?.longitude ?? null,
  }));
  const [values, setValues] = useState(initialValues);
  const [mapOpen, setMapOpen] = useState(false);
  const [clock, setClock] = useState(schedulingClock);
  const [touched, setTouched] = useState({});
  const [serverErrors, setServerErrors] = useState({});
  const [submitError, setSubmitError] = useState("");
  const [loading, setLoading] = useState(false);
  const localErrors = validationKeys(values, clock);
  const unchanged = appointment && FIELD_NAMES.every((key) => values[key] === initialValues[key]);
  const canSubmit = !unchanged && !Object.values(localErrors).some(Boolean);
  const supervisor = supervisors.find(({ value }) => value === values.trainer_id);
  const language = i18n.resolvedLanguage ?? i18n.language;
  const locale = language?.startsWith("ar") ? "ar-SY" : "en-US";
  const durationOptions = DURATIONS.includes(initialValues.duration_minutes)
    ? DURATIONS : [...DURATIONS, initialValues.duration_minutes].sort((a, b) => a - b);
  const durations = durationOptions.map((value) => ({
    value,
    label: DURATIONS.includes(value) ? t(`applicants.interviewDurations.${value}`)
      : t("applicants.interviewDurationMinutes", { count: value }),
  }));

  useEffect(() => {
    const timer = window.setInterval(() => setClock(schedulingClock()), 15_000);
    return () => window.clearInterval(timer);
  }, []);

  function updateField(key, value) {
    setValues((previous) => ({ ...previous, [key]: value }));
    setServerErrors((previous) => ({ ...previous, [key]: undefined, ...(key === "date" ? { time: undefined } : {}) }));
    setSubmitError("");
  }

  function updateCoordinates({ latitude, longitude }) {
    setValues((previous) => ({ ...previous, latitude, longitude }));
    setServerErrors((previous) => ({ ...previous, latitude: undefined, longitude: undefined }));
    setSubmitError("");
  }

  function clearCoordinates() {
    updateCoordinates({ latitude: null, longitude: null });
    setMapOpen(false);
  }

  function touch(key) {
    setTouched((previous) => ({ ...previous, [key]: true }));
    if (key === "time" || key === "date") setClock(schedulingClock());
  }

  function errorFor(key) {
    const localError = localErrors[key];
    if (touched[key] && localError) {
      return t(`applicants.interviewValidation.${localError}`);
    }
    return serverErrors[key];
  }

  function fieldId(key) {
    return `${prefix}-${key}`;
  }

  function errorId(key) {
    return errorFor(key) ? `${fieldId(key)}-error` : undefined;
  }

  function fieldError(key) {
    const message = errorFor(key);
    return message && <p className={styles.error} id={errorId(key)} role="alert">{message}</p>;
  }

  function inputProps(key) {
    return {
      id: fieldId(key), name: key, value: values[key], required: true,
      disabled: loading, className: styles.control,
      "aria-invalid": Boolean(errorId(key)), "aria-describedby": errorId(key),
      onChange: (event) => updateField(key, event.target.value), onBlur: () => touch(key),
    };
  }

  async function handleSubmit(event, forceClose) {
    event.preventDefault();
    if (submitting.current || unchanged) return;
    const currentClock = schedulingClock();
    setClock(currentClock);
    setTouched(Object.fromEntries(FIELD_NAMES.map((key) => [key, true])));
    if (Object.values(validationKeys(values, currentClock)).some(Boolean)) return;

    for (const key of ["date", "time"]) {
      const field = event.currentTarget.elements.namedItem(key);
      if (!field.validity.valid || field.value !== values[key]) {
        field.reportValidity();
        return;
      }
    }

    submitting.current = true;
    setLoading(true);
    setServerErrors({});
    setSubmitError("");
    try {
      const payload = {
        trainer_id: values.trainer_id,
        time: `${values.date} ${values.time}`,
        duration_minutes: values.duration_minutes,
        location: values.location.trim(),
      };
      if (values.latitude != null && values.longitude != null) {
        payload.latitude = values.latitude;
        payload.longitude = values.longitude;
      } else if (appointment?.latitude != null || appointment?.longitude != null) {
        payload.latitude = null;
        payload.longitude = null;
      }
      if (appointment) {
        await rescheduleInterviewApi(applicant.id, appointment.interview_id, {
          ...payload, schedule_version: appointment.schedule_version,
        }, language);
      } else {
        await createInterviewApi(applicant.id, payload, language);
      }
    } catch (error) {
      const response = error.response?.data;
      const fields = Object.fromEntries(FIELD_NAMES.flatMap((key) => {
        const messages = response?.errors?.[key];
        const message = Array.isArray(messages) ? messages[0] : messages;
        return typeof message === "string" && message ? [[key, message]] : [];
      }));
      setServerErrors(fields);
      if (!Object.keys(fields).length) {
        setSubmitError(typeof response?.message === "string" && response.message
          ? response.message : t("applicants.interviewSaveError"));
      }
      submitting.current = false;
      setLoading(false);
      return;
    }
    toast.success(t(appointment ? "interviews.rescheduleSaved" : "applicants.toast.interviewScheduled"));
    forceClose();
    void update?.(true);
  }

  return (
    <>
      <GuardedFormModal
        legacyLayout
        title={t(appointment ? "interviews.rescheduleTitle" : "applicants.interviewTitle", { name: applicant.full_name || applicant.name })}
        initialValues={initialValues}
        currentValues={values}
        isSubmitting={loading}
        onClose={onClose}
        onDiscard={() => {
          setValues(initialValues);
          setMapOpen(false);
        }}
        confirmOnBackdrop
        overlayClassName={styles.overlay}
        dialogClassName={styles.dialog}
      >
        {({ forceClose }) => (
          <form className={styles.form} noValidate aria-busy={loading} onSubmit={(event) => handleSubmit(event, forceClose)}>
            <div className={styles.fieldGroup}>
              <InterviewListbox
                id={fieldId("trainer_id")}
                label={t("applicants.supervisorName")}
                placeholder={t("applicants.chooseSupervisor")}
                value={values.trainer_id}
                options={supervisors}
                onChange={(value) => updateField("trainer_id", value)}
                onBlur={() => touch("trainer_id")}
                disabled={loading}
                errorId={errorId("trainer_id")}
                searchLabel={supervisors.length > 6 ? t("applicants.searchInterviewSupervisors") : undefined}
                emptyLabel={t("applicants.noInterviewSupervisors")}
              />
              {fieldError("trainer_id")}
            </div>
            <div className={styles.dateTime}>
              <div className={styles.field}>
                <label htmlFor={fieldId("date")}>{t("applicants.interviewDate")}</label>
                <Input type="date" min={clock.date} {...inputProps("date")} />
                {fieldError("date")}
              </div>
              <div className={styles.field}>
                <label htmlFor={fieldId("time")}>{t("applicants.interviewTime")}</label>
                <Input type="time" min={values.date === clock.date ? clock.minTimeToday : OPENING_TIME}
                  max={LAST_START_TIME} {...inputProps("time")} />
                {fieldError("time")}
              </div>
            </div>
            <div className={styles.fieldGroup}>
              <InterviewListbox
                id={fieldId("duration_minutes")}
                label={t("applicants.interviewDuration")}
                value={values.duration_minutes}
                options={durations}
                icon={Hourglass}
                onChange={(value) => updateField("duration_minutes", value)}
                onBlur={() => touch("duration_minutes")}
                disabled={loading}
                errorId={errorId("duration_minutes")}
              />
              {fieldError("duration_minutes")}
            </div>
            <div className={styles.field}>
              <label htmlFor={fieldId("location")}>{t("applicants.interviewLocation")}</label>
              <div className={styles.inputIcon}>
                <MapPin size={18} className={styles.fieldIcon} aria-hidden="true" />
                <Input type="text" maxLength={255} {...inputProps("location")} />
              </div>
              {fieldError("location")}
              <div className={styles.mapActions}>
                <button
                  type="button"
                  className={styles.mapButton}
                  onClick={() => setMapOpen((open) => !open)}
                  disabled={loading}
                  aria-expanded={mapOpen}
                >
                  <Map size={15} aria-hidden="true" />
                  <span>{t(mapOpen ? "applicants.hideMap" : "applicants.pickOnMap")}</span>
                </button>
                {values.latitude != null && values.longitude != null && (
                  <div className={styles.coordsBadge}>
                    <span dir="ltr">{Number(values.latitude).toFixed(5)}, {Number(values.longitude).toFixed(5)}</span>
                    <button
                      type="button"
                      className={styles.clearPin}
                      onClick={clearCoordinates}
                      disabled={loading}
                      aria-label={t("applicants.clearPin")}
                      title={t("applicants.clearPin")}
                    >
                      <X size={14} aria-hidden="true" />
                    </button>
                  </div>
                )}
              </div>
              {fieldError("latitude") || fieldError("longitude")}
            </div>
            <div className={styles.liveRegion} aria-live="polite">
              {supervisor && !localErrors.date && !localErrors.time &&
                <AppointmentSummary date={values.date} time={values.time} duration={values.duration_minutes}
                  name={supervisor.label} locale={locale} />}
            </div>
            {submitError && <p className={styles.submitError} role="alert">{submitError}</p>}
            <Button type="submit" className={styles.confirm} loading={loading} disabled={!canSubmit}>
              {t(appointment ? "interviews.saveReschedule" : "applicants.confirmInterview")}
            </Button>
          </form>
        )}
      </GuardedFormModal>
      {mapOpen && (
        <InterviewLocationMap
          latitude={values.latitude}
          longitude={values.longitude}
          onChange={updateCoordinates}
          onClose={() => setMapOpen(false)}
          disabled={loading}
        />
      )}
    </>
  );
}
