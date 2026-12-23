import { useMemo, useState } from "react";
import { useTranslation } from "react-i18next";
import Button from "../../../../components/ui/Button";
import { Field, Input, Select, Textarea } from "../../../../components/ui/Field";
import GuardedFormModal from "../../../../components/ui/GuardedFormModal";
import { isFormDirty } from "../../../../utils/formEquality";
import { matchingError } from "./MatchingFeedback";
import { PositionTerms } from "./MatchingTerminology";
import styles from "./MatchingPlacements.module.css";

const CITIES = [
  "damascus", "rural damascus", "aleppo", "homs", "hama", "latakia", "tartus", "idlib",
  "deir ez zor", "raqqa", "hasakah", "dara", "quneitra", "as sweida", "jableh", "qamishli",
];

const toLines = (items) => items?.join("\n") ?? "";
const toList = (lines) => Array.from(new Set(lines.split("\n").map((line) => line.trim()).filter(Boolean)));
const optionalNumber = (value) => value === "" ? null : Number(value);

function initialFields(position) {
  const constraints = position?.constraints ?? {};
  return {
    title: position?.title ?? "",
    department_id: position?.department_id ?? "",
    min_seats: position?.min_seats ?? 0,
    max_seats: position?.max_seats ?? 1,
    description: position?.description ?? "",
    responsibilities: position?.responsibilities ?? "",
    academic_level: position?.academic_level ?? "",
    experience_level: position?.experience_level ?? "",
    required_skills: toLines(position?.required_skills),
    preferred_skills: toLines(position?.preferred_skills),
    target_majors: toLines(position?.target_majors),
    allowed_cities: constraints.allowed_cities ?? [],
    min_gpa: constraints.min_gpa ?? "",
    min_year_of_study: constraints.min_year_of_study ?? "",
    requires_full_time_commitment: constraints.requires_full_time_commitment ?? false,
    required_majors: toLines(constraints.required_majors),
    must_have_keywords: toLines(constraints.must_have_keywords),
  };
}

function positionPayload(fields) {
  return {
    title: fields.title.trim(),
    department_id: Number(fields.department_id),
    min_seats: Number(fields.min_seats),
    max_seats: Number(fields.max_seats),
    description: fields.description.trim(),
    responsibilities: fields.responsibilities.trim(),
    academic_level: fields.academic_level.trim(),
    experience_level: fields.experience_level.trim(),
    required_skills: toList(fields.required_skills),
    preferred_skills: toList(fields.preferred_skills),
    target_majors: toList(fields.target_majors),
    constraints: {
      allowed_cities: fields.allowed_cities,
      min_gpa: optionalNumber(fields.min_gpa),
      min_year_of_study: optionalNumber(fields.min_year_of_study),
      requires_full_time_commitment: fields.requires_full_time_commitment,
      required_majors: toList(fields.required_majors),
      must_have_keywords: toList(fields.must_have_keywords),
    },
  };
}

export default function MatchingPositionEditor({ position, departments, catalog = false, readOnly, onSave, onClose }) {
  const { t } = useTranslation("matching");
  const initialValues = useMemo(() => initialFields(position ?? (catalog ? { department_id: departments[0].id } : null)), [position, catalog, departments]);
  const [fields, setFields] = useState(initialValues);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);

  function setField(name, value) {
    setFields((current) => ({ ...current, [name]: value }));
  }

  function control(name) {
    return { name, value: fields[name], onChange: (event) => setField(name, event.target.value) };
  }

  function cityChange(city, checked) {
    setFields((current) => ({
      ...current,
      allowed_cities: checked
        ? [...current.allowed_cities, city]
        : current.allowed_cities.filter((choice) => choice !== city),
    }));
  }

  async function submit(event, markSubmitted) {
    event.preventDefault();
    if (busy || readOnly) return;
    const payload = positionPayload(fields);
    if (payload.min_seats > payload.max_seats) {
      setError(t("positions.invalidSeats"));
      return;
    }
    setError("");
    setBusy(true);
    try {
      await onSave(payload);
      markSubmitted();
    } catch (failure) {
      setError(matchingError(t, failure));
      setBusy(false);
    }
  }

  const options = [...departments];
  if (position && !options.some((department) => String(department.id) === String(position.department_id))) {
    options.push({ id: position.department_id, name: position.department_name ?? t("positions.departmentById", { id: position.department_id }) });
  }

  return (
    <GuardedFormModal
      title={t(readOnly ? "positions.view" : position ? "positions.edit" : "positions.add")}
      isDirty={!readOnly && isFormDirty(initialValues, fields)}
      isSubmitting={busy}
      onClose={onClose}
      onDiscard={() => setFields(initialValues)}
    >
      {({ requestClose, markSubmitted }) => (
        <form className={styles.editor} onSubmit={(event) => submit(event, markSubmitted)}>
          {catalog && <p className={styles.muted}>{t("catalog.independent")}</p>}
          <fieldset className={styles.formGrid} disabled={readOnly || busy}>
            <Field label={t("positions.title")}><Input {...control("title")} required maxLength={255} /></Field>
            <Field label={t("positions.department")}>
              <Select {...control("department_id")} disabled={catalog || Boolean(position?.position_definition_id)} required>
                <option value="">{t("positions.chooseDepartment")}</option>
                {options.map((department) => <option key={department.id} value={department.id}>{department.name}</option>)}
              </Select>
            </Field>
            <Field label={t(catalog ? "catalog.defaultMin" : "positions.min_seats")}><Input {...control("min_seats")} type="number" min="0" step="1" required /></Field>
            <Field label={t(catalog ? "catalog.defaultMax" : "positions.max_seats")}><Input {...control("max_seats")} type="number" min="1" step="1" required /></Field>
            <Field label={t("positions.description")}><Textarea {...control("description")} maxLength={16000} /></Field>
            <Field label={t("positions.responsibilities")}><Textarea {...control("responsibilities")} maxLength={16000} /></Field>
          </fieldset>

          {!readOnly && !busy && <PositionTerms add={(field, label) => setField(field, toLines(toList(fields[field] + "\n" + label)))} />}
          <fieldset className={styles.formGrid} disabled={readOnly || busy} aria-describedby="matching-requirement-hint">
            <legend>{t("positions.matchingCriteria")}</legend>
            <p id="matching-requirement-hint" className={styles.spanForm}>{t("positions.onePerLine")}</p>
            {["required_skills", "preferred_skills", "target_majors"].map((name) => (
              <Field key={name} label={t(`positions.${name}`)}><Textarea {...control(name)} rows={2} /></Field>
            ))}
            <Field label={t("positions.academic_level")}><Input {...control("academic_level")} maxLength={255} /></Field>
            <Field label={t("positions.experience_level")}><Input {...control("experience_level")} maxLength={255} /></Field>
          </fieldset>

          <fieldset className={styles.formGrid} disabled={readOnly || busy} aria-describedby="matching-eligibility-hint">
            <legend>{t("positions.hardRequirements")}</legend>
            <p id="matching-eligibility-hint" className={styles.spanForm}>{t("positions.hardRequirementsHint")}</p>
            <Field label={t("positions.min_gpa")}><Input {...control("min_gpa")} type="number" min="0" max="100" step="0.01" /></Field>
            <Field label={t("positions.min_year_of_study")}><Input {...control("min_year_of_study")} type="number" min="1" step="1" /></Field>
            {["required_majors", "must_have_keywords"].map((name) => (
              <Field key={name} label={t(`positions.${name}`)}><Textarea {...control(name)} rows={2} /></Field>
            ))}
            <label className={styles.checkRow + " " + styles.spanForm}>
              <input type="checkbox" checked={fields.requires_full_time_commitment} onChange={(event) => setField("requires_full_time_commitment", event.target.checked)} />
              {t("positions.requires_full_time_commitment")}
            </label>
            <fieldset className={styles.cityList + " " + styles.spanForm}>
              <legend>{t("positions.allowed_cities")}</legend>
              <p>{t("positions.allCitiesIfEmpty")}</p>
              <div>
                {CITIES.map((city) => (
                  <label key={city} className={styles.checkRow}>
                    <input type="checkbox" checked={fields.allowed_cities.includes(city)} onChange={(event) => cityChange(city, event.target.checked)} />
                    {t(`common:city.${city === "dara" ? "daraa" : city}`)}
                  </label>
                ))}
              </div>
            </fieldset>
          </fieldset>

          {error && <p role="alert" className={styles.error}>{error}</p>}
          <div className={styles.actions}>
            <Button variant="secondary" onClick={requestClose} disabled={busy}>{t(readOnly ? "common:action.close" : "common:action.cancel")}</Button>
            {!readOnly && <Button type="submit" loading={busy}>{t("common:action.save")}</Button>}
          </div>
        </form>
      )}
    </GuardedFormModal>
  );
}
