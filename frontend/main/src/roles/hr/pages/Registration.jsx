import Pagination from "../../../components/ui/Pagination";
import { cardPage, cardPageSizes } from "../../../hooks/useCardPage";
import { Link, useLocation, useNavigate, useSearchParams } from "react-router-dom";
import { useEffect, useId, useRef, useState } from "react";
import { useTranslation } from "react-i18next";
import { Archive, ArchiveRestore, History, CalendarDays, CircleAlert, ClipboardList, Download, Pencil, Plus, School, Trash2 } from "lucide-react";
import { toast } from "react-toastify";
import Badge from "../../../components/ui/Badge";
import Button from "../../../components/ui/Button";
import Card from "../../../components/ui/Card";
import { Field, Input, Select } from "../../../components/ui/Field";
import fieldStyles from "../../../components/ui/Field.module.css";
import form from "../../../components/ui/Form.module.css";
import DiscardChangesDialog from "../../../components/ui/DiscardChangesDialog";
import Loading from "../../../components/ui/Loading";
import Modal from "../../../components/ui/Modal";
import SearchFilterBar from "../../../components/ui/SearchFilterBar";
import useDebouncedValue from "../../../hooks/useDebouncedValue";
import useModalCloseGuard from "../../../hooks/useModalCloseGuard";
import FloatingActionButton from "../../../components/ui/FloatingActionButton";
import layout from "../../../components/layout/PageLayout.module.css";
import { isHistoricalProgram } from "../workspace/programPresentation";
import ProgramActions from "../components/ProgramActions";
import ApplicantExportModal from "../components/ApplicantExportModal";
import ApplicationFormEditor from "../components/ApplicationFormEditor";
import useRegistration from "../../../hooks/HrHooks/useRegistration";
import styles from "./Registration.module.css";

const dateLabels = {
  start_date: "startDate",
  end_date: "endDate",
  application_start_date: "startDateRegistration",
  application_end_date: "endDateRegistration",
};

const phases = ["upcoming", "registration_open", "registration_closed", "in_progress", "completed", "archived"];

const phaseTones = { registration_open: "green", in_progress: "blue", upcoming: "amber" };

const dateFormatter = new Intl.DateTimeFormat("en-AU", {
  day: "numeric",
  month: "numeric",
  year: "2-digit",
  timeZone: "UTC",
});

function formatDate(isoDate) {
  return isoDate ? dateFormatter.format(new Date(`${isoDate}T00:00:00Z`)) : "";
}

function parseDate(value) {
  const text = value.trim();
  const short = /^(\d{1,2})\/(\d{1,2})\/(\d{2}|\d{4})$/.exec(text);
  let isoDate = text;
  if (short) {
    const [, day, month, year] = short;
    isoDate = `${year.length === 2 ? `20${year}` : year}-${month.padStart(2, "0")}-${day.padStart(2, "0")}`;
  }
  if (!/^[1-9]\d{3}-\d{2}-\d{2}$/.test(isoDate)) return "";
  const date = new Date(`${isoDate}T00:00:00Z`);
  return Number.isNaN(date.getTime()) || date.toISOString().slice(0, 10) !== isoDate ? "" : isoDate;
}

function ErrorMessage({ id, children }) {
  return (
    <p id={id} className={styles.error} role="alert">
      <CircleAlert size={16} aria-hidden="true" />
      <span>{children}</span>
    </p>
  );
}

function ProgramDateField({ name, label, value, onChange, disabled, error, min, max }) {
  const { t } = useTranslation("hr");
  const id = useId();
  const picker = useRef(null);
  const isoDate = parseDate(value);
  const hasPicker = typeof HTMLInputElement.prototype.showPicker === "function";

  return (
    <div className={fieldStyles.field}>
      <label className={fieldStyles.label} htmlFor={id}>{label}</label>
      <div className={styles.dateControl} dir="ltr">
        <Input id={id} name={name} value={isoDate === value ? formatDate(isoDate) : value}
          placeholder="D/M/YY" required disabled={disabled} aria-invalid={!!error}
          aria-describedby={error ? `${id}-error` : undefined}
          onChange={(event) => onChange(event.target.value)}
          onBlur={() => { if (isoDate && isoDate !== value) onChange(isoDate); }} />
        {hasPicker && (
          <>
            <input ref={picker} className={styles.nativeDate} type="date" value={isoDate} min={min} max={max}
              tabIndex={-1} aria-hidden="true" disabled={disabled}
              onChange={(event) => onChange(event.target.value)} />
            <button type="button" className={styles.calendarButton} disabled={disabled}
              aria-label={t("registration.openCalendar", { field: label })}
              onClick={() => picker.current.showPicker()}>
              <CalendarDays size={17} aria-hidden="true" />
            </button>
          </>
        )}
      </div>
      {error && <ErrorMessage id={`${id}-error`}>{error}</ErrorMessage>}
    </div>
  );
}

function validateDates(fields, t) {
  const errors = {};
  for (const key of Object.keys(dateLabels)) {
    if (!fields[key]) errors[key] = t("registration.invalidDate");
  }
  if (fields.application_end_date && fields.application_start_date && fields.application_end_date < fields.application_start_date) {
    errors.application_end_date = t("registration.registrationOrder");
  }
  if (fields.start_date && fields.application_end_date && fields.start_date <= fields.application_end_date) {
    errors.start_date = t("registration.trainingAfterRegistration");
  }
  if (fields.end_date && fields.start_date && fields.end_date < fields.start_date) {
    errors.end_date = t("registration.trainingOrder");
  }
  return errors;
}

function ProgramEditor({ program, latestStartDate, onClose, onSave, reload }) {
  const { t } = useTranslation("hr");
  const [initialFields] = useState(() => Object.fromEntries(
    ["name", ...Object.keys(dateLabels)].map((key) => [key, program?.[key] ?? ""])
  ));
  const [fields, setFields] = useState(initialFields);
  const [errors, setErrors] = useState({});
  const [saveError, setSaveError] = useState(null);
  const [confirmed, setConfirmed] = useState(false);
  const [hasApplicants, setHasApplicants] = useState(program?.has_applicants);
  const [saving, setSaving] = useState(false);
  const submitting = useRef(false);
  const clockParts = Object.fromEntries(new Intl.DateTimeFormat("en", {
    timeZone: "Asia/Damascus", year: "numeric", month: "2-digit", day: "2-digit",
  }).formatToParts(new Date()).map(({ type, value }) => [type, value]));
  const today = `${clockParts.year}-${clockParts.month}-${clockParts.day}`;
  const dates = Object.fromEntries(Object.keys(dateLabels).map((key) => [key, parseDate(fields[key])]));
  const initialDates = Object.fromEntries(Object.keys(dateLabels).map((key) => [key, parseDate(initialFields[key])]));
  const changedDates = program && Object.keys(dateLabels).some((key) => dates[key] !== program[key]);
  const needsConfirmation = hasApplicants && changedDates;
  const dirty = fields.name !== initialFields.name
    || confirmed
    || Object.keys(dateLabels).some((key) => fields[key] !== initialFields[key] && !(dates[key] && dates[key] === initialDates[key]));

  const guard = useModalCloseGuard({
    isOpen: true,
    isDirty: dirty,
    isSubmitting: saving,
    onClose,
  });

  function change(key, value) {
    setFields((prev) => ({ ...prev, [key]: value }));
    setErrors({});
    setSaveError(null);
    if (key !== "name" && parseDate(value) !== dates[key]) setConfirmed(false);
  }

  async function submit(event) {
    event.preventDefault();
    if (submitting.current || (needsConfirmation && !confirmed)) return;
    setSaveError(null);
    const draft = !program && event.nativeEvent.submitter?.value === "draft";
    const validation = validateDates(dates, t);
    for (const key of Object.keys(dateLabels)) {
      if (dates[key] && (!program || dates[key] !== initialDates[key]) && dates[key] < today) {
        validation[key] = t("registration.dateInPast");
      }
    }
    if (latestStartDate && dates.start_date !== initialDates.start_date && dates.start_date > latestStartDate) {
      validation.start_date = t("registration.planningHorizon", { date: latestStartDate });
    }
    if (!fields.name.trim()) validation.name = t("registration.nameRequired");
    setErrors(validation);
    if (Object.keys(validation).length) return;

    submitting.current = true;
    setSaving(true);
    try {
      const payload = { ...dates, name: fields.name.trim() };
      if (draft) payload.draft = true;
      if (program) {
        payload.expected_revision = program.revision;
        payload.confirm_date_change = !!(needsConfirmation && confirmed);
      }
      await onSave(program, payload);
      toast.success(t(program ? "registration.updated" : draft ? "registration.draftSaved" : "registration.created"));
      guard.forceClose();
    } catch (err) {
      const body = err.response?.data;
      const reason = body?.data?.reason;
      if (reason === "confirm_dates") {
        setHasApplicants(true);
        setConfirmed(false);
      } else if (reason === "stale" || [403, 404].includes(err.response?.status)) {
        toast.error(reason === "stale" ? t("registration.stale") : body?.message);
        guard.forceClose();
        reload();
      } else {
        const fieldErrors = Object.fromEntries(
          Object.entries(body?.errors ?? {}).filter(([key]) => key in fields).map(([key, values]) => [key, values[0]])
        );
        setErrors(fieldErrors);
        if (!Object.keys(fieldErrors).length) setSaveError(body?.message || t("registration.saveFailed"));
      }
    } finally {
      submitting.current = false;
      setSaving(false);
    }
  }

  return (
    <>
      <Modal title={t(program ? "registration.edit" : "registration.add")} {...guard.modalProps}>
        <form className={`${form.form} ${styles.editor}`} onSubmit={submit} noValidate>
          <div className={fieldStyles.field}>
            <Field label={t("registration.name")}>
              <Input name="name" value={fields.name} maxLength={program ? 255 : 30} required
                disabled={saving} aria-invalid={!!errors.name}
                aria-describedby={errors.name ? "registration-name-error" : undefined}
                onChange={(event) => change("name", event.target.value)} />
            </Field>
            {errors.name && <ErrorMessage id="registration-name-error">{errors.name}</ErrorMessage>}
          </div>
          {Object.entries(dateLabels).map(([key, label]) => (
            <ProgramDateField key={key} name={key} label={t(`registration.${label}`)}
              value={fields[key]} onChange={(value) => change(key, value)}
              disabled={saving} error={errors[key]} min={today} max={key === "start_date" ? latestStartDate ?? undefined : undefined} />
          ))}
          {needsConfirmation && (
            <label className={styles.warning}>
              <input type="checkbox" checked={confirmed} disabled={saving}
                onChange={(event) => setConfirmed(event.target.checked)} />
              {t("registration.confirmDates")}
            </label>
          )}
          {saveError && <ErrorMessage>{saveError}</ErrorMessage>}
          <Button type="submit" loading={saving} disabled={needsConfirmation && !confirmed}>
            {t(program ? "common:action.save" : "registration.publishNow")}
          </Button>
          {!program && <Button variant="secondary" type="submit" value="draft" disabled={saving}>{t("registration.saveDraft")}</Button>}
        </form>
      </Modal>
      <DiscardChangesDialog {...guard.dialogProps} />
    </>
  );
}

function ProgramName({ name }) {
  const viewportRef = useRef(null);
  const headingRef = useRef(null);
  const [marquee, setMarquee] = useState({ active: false, duration: 6, rtl: false });

  useEffect(() => {
    const viewport = viewportRef.current;
    const heading = headingRef.current;
    if (!viewport || !heading) return;

    const measure = () => {
      if (viewport.matches?.(":hover")) return;
      const textWidth = heading.scrollWidth;
      const viewWidth = viewport.clientWidth;
      const active = viewWidth > 0 && textWidth > viewWidth + 1;
      const rtl = typeof getComputedStyle === "function"
        && getComputedStyle(heading).direction === "rtl";
      const duration = Math.max(4, Math.round((textWidth / 45) * 10) / 10);
      setMarquee((prev) =>
        prev.active === active && prev.duration === duration && prev.rtl === rtl
          ? prev
          : { active, duration, rtl },
      );
    };

    measure();
    if (typeof ResizeObserver === "undefined") return undefined;
    const observer = new ResizeObserver(measure);
    observer.observe(viewport);
    return () => observer.disconnect();
  }, [name]);

  return (
    <div
      ref={viewportRef}
      dir="auto"
      className={styles.titleViewport}
      data-overflowing={marquee.active ? "true" : undefined}
    >
      <h3
        ref={headingRef}
        className={styles.title}
        style={marquee.active ? {
          "--marquee-duration": `${marquee.duration}s`,
          "--marquee-shift": marquee.rtl ? "50%" : "-50%",
        } : undefined}
      >
        <span className={styles.titleText}>{name}</span>
        {marquee.active && (
          <span className={styles.titleClone} aria-hidden="true">{name}</span>
        )}
      </h3>
    </div>
  );
}

export default function Registration() {
  const navigate = useNavigate();
  const { t } = useTranslation("hr");
  const { programs, canManage, canArchive, latestStartDate, loading, error, reload, save, remove, setArchived } = useRegistration();
  const [editor, setEditor] = useState(null);
  const [exportProgram, setExportProgram] = useState(null);
  const [formProgram, setFormProgram] = useState(null);
  const [action, setAction] = useState(null);
  const { search: returnSearch, state } = useLocation();
  const [params, setParams] = useSearchParams();
  const scrollRestored = useRef(false);
  const query = params.get("search") ?? "";
  const oldestFirst = params.get("sort") === "oldest";
  const requestedFilter = params.get("filter");
  const filter = ["all", ...phases].includes(requestedFilter) ? requestedFilter : "current";

  function setParam(key, value) {
    setParams((current) => {
      const next = new URLSearchParams(current);
      if (key !== "page") next.delete("page");
      if (value) next.set(key, value);
      else next.delete(key);
      return next;
    }, { replace: true });
  }
  const setQuery = (value) => setParam("search", value);
  const setFilter = (value) => setParam("filter", value === "current" ? "" : value);

  useEffect(() => {
    if (loading || error || scrollRestored.current || !Number.isFinite(state?.programsScroll)) return;
    const frame = requestAnimationFrame(() => {
      const scroll = document.querySelector("[data-page-scroll-frame]");
      if (scroll) scroll.scrollTop = state.programsScroll;
      scrollRestored.current = true;
    });
    return () => cancelAnimationFrame(frame);
  }, [loading, error, state]);
  const [busy, setBusy] = useState(false);
  const pending = useRef(false);
  const search = useDebouncedValue(query).trim().toLocaleLowerCase();
  const visiblePrograms = programs.filter((program) =>
    program.name.toLocaleLowerCase().includes(search) &&
    (filter === "all" || (filter === "current" ? !program.archived_at : program.phase === filter))
  ).sort((first, second) => {
    const priority = Number(second.phase === "in_progress") - Number(first.phase === "in_progress");
    if (priority !== 0) return priority;

    const byStartDate = (first.start_date ?? "").localeCompare(second.start_date ?? "");
    return oldestFirst ? byStartDate : -byStartDate;
  });

  const cards = cardPage(visiblePrograms, cardPageSizes.hrPrograms, params.get("page"),
    page => setParam("page", page === 1 ? "" : String(page)));

  async function confirmAction() {
    if (pending.current) return;
    pending.current = true;
    setBusy(true);
    const { type, program } = action;
    try {
      if (type === "delete") await remove(program);
      else {
        await setArchived(program, type === "archive");
        setFilter(type === "archive" ? "archived" : "current");
      }
      const success = { delete: "deleted", archive: "archived", restore: "restored" };
      toast.success(t(`registration.${success[type]}`));
      setAction(null);
    } catch (err) {
      const body = err.response?.data;
      const reason = body?.data?.reason;
      const message = ["opened", "linked", "unknown_history", "archived", "published_form"].includes(reason)
        ? t(`registration.blocks.${reason}`) : body?.message;
      toast.error(message || t("registration.saveFailed"));
      if ([403, 404, 409].includes(err.response?.status)) {
        setAction(null);
        reload();
      }
    } finally {
      pending.current = false;
      setBusy(false);
    }
  }

  if (loading) return <div data-page-scroll=""><Loading /></div>;
  if (error) return <div data-page-scroll="" role="alert">{t("registration.loadFailed")} <Button onClick={reload}>{t("registration.retry")}</Button></div>;

  return (
    <>
      <FloatingActionButton icon={Plus} onClick={() => setEditor({ program: null })}>
        {t("registration.add")}
      </FloatingActionButton>
      <div className={styles.programList} data-page-scroll="">
        <SearchFilterBar search={{ label: t("registration.search"), value: query, onChange: setQuery }}
          activeFilters={filter === "current" ? [] : [{
            key: "status", label: t(filter === "all" ? "registration.all" : `registration.phases.${filter}`),
            onRemove: () => setFilter("current"),
          }]}>
          <Field label={t("common:label.status")}>
            <Select value={filter} onChange={(event) => setFilter(event.target.value)}>
              <option value="current">{t("registration.current")}</option>
              <option value="all">{t("registration.all")}</option>
              {phases.map((phase) => <option key={phase} value={phase}>{t(`registration.phases.${phase}`)}</option>)}
            </Select>
          </Field>
          <Field label={t("registration.sortByStartDate")}>
            <Select value={oldestFirst ? "oldest" : "newest"} onChange={(event) =>
              setParam("sort", event.target.value === "oldest" ? "oldest" : "")}>
              <option value="newest">{t("workspace.newest")}</option>
              <option value="oldest">{t("workspace.oldest")}</option>
            </Select>
          </Field>
        </SearchFilterBar>
        {!visiblePrograms.length && <p role="status">{t("registration.noMatches")}</p>}
        <div className={styles.grid}>
          {cards.items.map((program) => (
            <section key={program.id} className={styles.card}>
              <Card as={Link} to={`/hr/dashboard?tab=analytics&training_program_id=${program.id}`}
                aria-label={program.name} className={`${layout.metricLink} ${styles.programLink}`}>
                <div className={styles.programHeading}>
                  <School className={styles.programIcon} color="#e60000" size={22} aria-hidden="true" />
                  <ProgramName name={program.name} />
                </div>
                <div className={styles.phaseRow}>
                  <Badge tone={phaseTones[program.phase]}>{t(`registration.phases.${program.phase}`)}</Badge>
                </div>
                <div className={styles.dateList}>
                  {Object.entries(dateLabels).map(([key, label]) => (
                    <div key={key} className={styles.dateRow}>
                      <span className={styles.bold}>{t(`registration.${label}`)}:</span>
                      <p className={styles.value} dir="ltr">{formatDate(program[key])}</p>
                    </div>
                  ))}
                </div>
              </Card>
              <ProgramActions program={program} actions={[
                ...(!program.is_draft && isHistoricalProgram(program) ? [{
                  label: t("historicalRecords.title"), icon: History,
                  run: () => navigate(`/hr/historical-records/${program.id}`, {
                    state: {
                      programsSearch: returnSearch,
                      programsScroll: document.querySelector("[data-page-scroll-frame]")?.scrollTop ?? 0,
                    },
                  }),
                }] : []),
                { label: t("applicantExports.open"), icon: Download, run: () => setExportProgram(program) },
                ...(canManage ? [
                  ...((program.lifecycle_phase ?? program.phase) !== "completed" ? [{ label: t("registration.edit"), icon: Pencil, run: () => setEditor({ program }) }] : []),
                  { label: t("applicationForm.manage"), icon: ClipboardList, run: () => setFormProgram(program) },
                  ...(canArchive ? [{
                    label: t(program.archived_at ? "registration.restore" : "registration.archive"),
                    icon: program.archived_at ? ArchiveRestore : Archive,
                    run: () => setAction({ type: program.archived_at ? "restore" : "archive", program }),
                  }] : []),
                  { label: t("registration.delete"), icon: Trash2, destructive: true,
                    reason: program.delete_block ? t(`registration.blocks.${program.delete_block}`) : null,
                    run: () => setAction({ type: "delete", program }) },
                ] : []),
              ]} />
            </section>
          ))}
        </div>
        <Pagination {...cards.pagination} />
      </div>
      {editor && <ProgramEditor program={editor.program} latestStartDate={latestStartDate} onClose={() => setEditor(null)} onSave={async (program, fields) => {
        await save(program, fields);
        if (!program) {
          setQuery("");
          setFilter(fields.draft ? "archived" : "current");
        }
      }} reload={reload} />}
      {formProgram && (
        <ApplicationFormEditor
          key={formProgram.id}
          program={formProgram}
          programs={programs}
          onClose={() => setFormProgram(null)}
          onPublished={() => {
            setFormProgram(null);
            toast.success(t("applicationForm.publishedNotice"));
            reload();
          }}
        />
      )}
      {exportProgram && <ApplicantExportModal key={exportProgram.id} program={exportProgram} onClose={() => setExportProgram(null)} />}
      {action && (
        <Modal size="small" title={t(`registration.${action.type}`)} onClose={() => !pending.current && setAction(null)}
          footer={
            <>
              <Button variant="secondary" disabled={busy} onClick={() => setAction(null)}>{t("common:action.cancel")}</Button>
              <Button loading={busy} onClick={confirmAction}>{t(`registration.${action.type}`)}</Button>
            </>
          }
        >
          <p>{t(`registration.confirmAction.${action.type}`, { name: action.program.name })}</p>
        </Modal>
      )}
    </>
  );
}
