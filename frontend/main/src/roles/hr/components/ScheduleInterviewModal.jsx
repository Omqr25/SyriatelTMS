import { useEffect, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import { createInterviewApi, getInterviewAvailability } from "../../../Api/HrApi/interviewApi";
import Button from "../../../components/ui/Button";
import { Field, Input, Select } from "../../../components/ui/Field";
import GuardedFormModal from "../../../components/ui/GuardedFormModal";
import form from "../../../components/ui/Form.module.css";
import styles from "./ScheduleInterviewModal.module.css";

const DURATIONS = [15, 30, 45, 60];

function todayInDamascus() {
  const parts = new Intl.DateTimeFormat("en", {
    timeZone: "Asia/Damascus", year: "numeric", month: "2-digit", day: "2-digit",
  }).formatToParts(new Date());
  const date = Object.fromEntries(parts.map(({ type, value }) => [type, value]));
  return `${date.year}-${date.month}-${date.day}`;
}

function minutes(time) {
  const [hours, minutes] = time.split(":").map(Number);
  return hours * 60 + minutes;
}

function endTime(time, duration) {
  const total = minutes(time) + duration;
  return [Math.floor(total / 60), total % 60].map((value) => String(value).padStart(2, "0")).join(":");
}

export default function ScheduleInterviewModal({ applicant, onClose, update }) {
  const { t, i18n } = useTranslation("hr");
  const supervisors = Array.isArray(applicant.supervisors)
    ? applicant.supervisors : applicant.supervisors ? [applicant.supervisors] : [];
  const [initialValues] = useState(() => ({
    trainer_id: supervisors.length === 1 ? String(supervisors[0].id) : "",
    date: "",
    time: "",
    duration_minutes: 30,
    location: t("applicants.defaultLocation"),
  }));
  const [values, setValues] = useState(initialValues);
  const [loading, setLoading] = useState(false);
  const [availability, setAvailability] = useState(null);
  const [attempt, setAttempt] = useState(0);
  const [saveError, setSaveError] = useState("");
  const submission = useRef(false);
  const { trainer_id, date, time, duration_minutes, location } = values;
  const language = i18n.language;
  const today = todayInDamascus();
  const weekday = new Date(`${date}T00:00:00Z`).getUTCDay();
  const nonWorkingDay = weekday === 5 || weekday === 6;
  const canLoad = trainer_id && date && date >= today && !nonWorkingDay;
  const key = canLoad ? `${applicant.id}:${trainer_id}:${date}:${duration_minutes}:${attempt}:${language}` : null;
  const current = key && availability?.key === key ? availability : null;
  const slots = current?.data?.slots ?? [];
  const selected = slots.find((slot) => slot.time === time);
  const availableSlots = slots.filter((slot) => slot.available);
  const anchor = time ? minutes(time) : 0;
  const hasSameDayAlternatives = !selected?.available && availableSlots.length > 0 && availableSlots.length < slots.length;
  const suggestions = hasSameDayAlternatives
    ? availableSlots.sort((a, b) => Math.abs(minutes(a.time) - anchor) - Math.abs(minutes(b.time) - anchor)).slice(0, 3)
    : current?.data?.alternatives ?? [];
  const timeFormatter = new Intl.DateTimeFormat(language, { hour: "numeric", minute: "2-digit", timeZone: "UTC" });
  const dateFormatter = new Intl.DateTimeFormat(language, { weekday: "short", month: "short", day: "numeric", timeZone: "UTC" });
  const clock = (value) => timeFormatter.format(new Date(`2000-01-01T${value}:00Z`));

  useEffect(() => {
    if (!key) return;
    const request = new AbortController();
    getInterviewAvailability(applicant.id, { trainer_id, date, duration_minutes }, request.signal, language)
      .then((data) => {
        if (!request.signal.aborted) setAvailability({ key, data });
      }).catch((failure) => {
        if (!request.signal.aborted) setAvailability({ key, error: failure.response?.data?.message || true });
      });
    return () => request.abort();
  }, [applicant.id, date, duration_minutes, key, language, trainer_id]);

  function updateField(field, value) {
    setSaveError("");
    setValues((previous) => ({ ...previous, [field]: value }));
  }

  function chooseSuggestion(slot) {
    setSaveError("");
    setValues((previous) => ({ ...previous, date: slot.date, time: slot.time }));
  }

  async function submit(event, forceClose) {
    event.preventDefault();
    if (submission.current || !selected?.available) return;
    submission.current = true;
    setLoading(true);
    setSaveError("");
    try {
      await createInterviewApi(applicant.id, { trainer_id, time: `${date} ${time}`, duration_minutes, location }, language);
    } catch (failure) {
      const response = failure.response?.data;
      setSaveError(Object.values(response?.errors ?? {}).flat().find((message) => typeof message === "string")
        ?? (typeof response?.message === "string" ? response.message : t("applicants.interviewSaveError")));
      if (response?.data?.reason === "interview_conflict") setAttempt((value) => value + 1);
      submission.current = false;
      setLoading(false);
      return;
    }

    toast.success(t("applicants.toast.interviewScheduled"));
    forceClose();
    void update?.(true);
  }

  return (
    <GuardedFormModal title={t("applicants.interviewTitle", { name: applicant.full_name || applicant.name })}
      initialValues={initialValues} currentValues={values} isSubmitting={loading}
      onClose={onClose} onDiscard={() => setValues(initialValues)}>
      {({ forceClose }) => (
        <form className={form.form} onSubmit={(event) => submit(event, forceClose)}>
          <fieldset className={styles.fields} disabled={loading}>
            <Field label={t("applicants.supervisorName")}>
              <Select name="trainer_id" required value={trainer_id} onChange={(event) => updateField("trainer_id", event.target.value)}>
                <option value="">{t("applicants.chooseSupervisor")}</option>
                {supervisors.map((supervisor) => <option key={supervisor.id} value={supervisor.id}>{supervisor.name}</option>)}
              </Select>
            </Field>
            <div className={styles.dateTime}>
              <Field label={t("applicants.interviewDate")}>
                <Input type="date" name="date" min={today} value={date} required aria-invalid={nonWorkingDay}
                  onChange={(event) => updateField("date", event.target.value)} />
              </Field>
              <Field label={t("applicants.interviewTime")}>
                <Select name="time" required value={time} disabled={!current?.data || !slots.length}
                  aria-invalid={Boolean(time && current?.data && !selected?.available)}
                  onChange={(event) => updateField("time", event.target.value)}>
                  <option value="">{t("applicants.chooseInterviewTime")}</option>
                  {time && !selected && <option value={time} disabled>
                    {t("applicants.interviewUnavailableSlot", { time: clock(time) })}
                  </option>}
                  {slots.map((slot) => <option key={slot.time} value={slot.time} disabled={!slot.available}>
                    {slot.available ? clock(slot.time) : t("applicants.interviewUnavailableSlot", { time: clock(slot.time) })}
                  </option>)}
                </Select>
              </Field>
            </div>
            {nonWorkingDay && <p className={form.error} role="alert">{t("applicants.interviewNonWorkingDay")}</p>}
            {key && !current && <p className={styles.hint} role="status">{t("applicants.interviewAvailabilityLoading")}</p>}
            {current?.error && <div className={styles.availabilityError}>
              <p className={form.error} role="alert">{typeof current.error === "string" ? current.error : t("applicants.interviewAvailabilityError")}</p>
              <Button size="sm" variant="secondary" onClick={() => setAttempt((value) => value + 1)}>{t("applicants.interviewRetry")}</Button>
            </div>}
            {current?.data && !availableSlots.length && <p className={styles.hint} role="status">{t("applicants.interviewNoSlots")}</p>}
            {suggestions.length > 0 && <div className={styles.suggestions}>
              <span>{t("applicants.interviewAlternatives")}</span>
              <div>{suggestions.map((slot) => <Button key={`${slot.date}:${slot.time}`} size="sm" variant="secondary"
                onClick={() => chooseSuggestion(slot)}>{slot.date !== date && `${dateFormatter.format(new Date(`${slot.date}T00:00:00Z`))} · `}{clock(slot.time)}</Button>)}</div>
            </div>}
            <fieldset className={styles.duration}>
              <legend>{t("applicants.interviewDuration")}</legend>
              <div className={styles.segments}>
                {DURATIONS.map((option) => (
                  <label key={option} className={styles.segment}>
                    <input type="radio" name="duration_minutes" value={option} checked={duration_minutes === option}
                      onChange={() => updateField("duration_minutes", option)} />
                    {t("applicants.interviewMinutes", { count: option })}
                  </label>
                ))}
              </div>
            </fieldset>
            <dl className={styles.summary} aria-live="polite">
              <div><dt>{t("applicants.interviewTime")}</dt><dd>{time ? <bdi>{clock(time)}</bdi> : "—"}</dd></div>
              <div><dt>{t("applicants.interviewEndTime")}</dt><dd>{time ? <bdi>{clock(endTime(time, duration_minutes))}</bdi> : "—"}</dd></div>
              <div><dt>{t("applicants.interviewDuration")}</dt><dd>{t("applicants.interviewMinutes", { count: duration_minutes })}</dd></div>
            </dl>
            <Field label={t("applicants.interviewLocation")}>
              <Input type="text" name="location" required maxLength={255} value={location}
                onChange={(event) => updateField("location", event.target.value)} />
            </Field>
          </fieldset>
          {saveError && <p className={form.error} role="alert">{saveError}</p>}
          <Button type="submit" loading={loading} disabled={!selected?.available}>{t("applicants.confirmInterview")}</Button>
        </form>
      )}
    </GuardedFormModal>
  );
}
