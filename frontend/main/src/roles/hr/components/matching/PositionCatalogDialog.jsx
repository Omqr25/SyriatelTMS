import { useCallback, useState } from "react";
import { useTranslation } from "react-i18next";
import { getPositionDefinitions, importPosition, previewPosition, syncPosition } from "../../../../Api/HrApi/matchingApi";
import Button from "../../../../components/ui/Button";
import Modal from "../../../../components/ui/Modal";
import { Field, Select } from "../../../../components/ui/Field";
import { MatchingLoadError, matchingError } from "./MatchingFeedback";
import useMatchingQuery from "./useMatchingQuery";
import styles from "./MatchingPlacements.module.css";

export default function PositionCatalogDialog({ program, position, rows, departments, onClose, onChange }) {
  const { t, i18n } = useTranslation("matching");
  const language = i18n.language;
  const load = useCallback((signal) => position
    ? previewPosition(program, position.id, language)
    : getPositionDefinitions(undefined, signal), [program, position, language]);
  const query = useMatchingQuery(load);
  const [selected, setSelected] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const available = position ? [] : (query.data ?? []).filter((item) =>
    !item.archived_at && !rows.some((row) => row.position_definition_id === item.id));
  const choice = available.find((item) => String(item.id) === selected);
  const changes = Object.entries(query.data?.changes ?? {});
  const canSubmit = !query.error && (position ? query.data?.confirmation &&
    (changes.length || query.data.revision !== position.definition_revision) : choice);

  async function submit() {
    setBusy(true);
    try {
      if (position) await syncPosition(program, position.id, query.data.confirmation, language);
      else await importPosition(program, choice, language);
      onChange();
      onClose();
    } catch (failure) {
      setError(matchingError(t, failure));
    } finally {
      setBusy(false);
    }
  }

  function display(field, value) {
    if (typeof value === "boolean") return t(value ? "catalog.yes" : "catalog.no");
    if (Array.isArray(value)) {
      return value.map((item) => field === "allowed_cities"
        ? t(`common:city.${item === "dara" ? "daraa" : item}`) : item).join(" · ") || "—";
    }
    return value ?? "—";
  }

  return <Modal title={t(position ? "catalog.preview" : "catalog.add")} onClose={() => !busy && onClose()}
    footer={<>
      <Button variant="secondary" disabled={busy} onClick={onClose}>{t("common:action.cancel")}</Button>
      <Button disabled={!canSubmit || Boolean(error)} loading={busy} onClick={submit}>
        {t(position ? "catalog.apply" : "catalog.import")}
      </Button>
    </>}>
    <div className={styles.section}>
      {query.error ? <MatchingLoadError retry={query.refresh} /> : query.loading ? <p>{t("loading")}</p> : position ? <>
        <h3><bdi>{position.title}</bdi> · {t("catalog.version")} {query.data.revision}</h3>
        <p className={styles.muted}>{t(changes.length ? "catalog.replace" : "catalog.identical")}</p>
        {changes.map(([field, values]) => <div key={field} className={styles.diff}>
          <strong>{t(`positions.${field}`)}</strong>
          <div>{t("catalog.current")} · <bdi>{display(field, values.before)}</bdi></div>
          <div>{t("catalog.proposed")} · <bdi>{display(field, values.after)}</bdi></div>
        </div>)}
      </> : available.length ? <>
        <Field label={t("catalog.choose")}>
          <Select value={selected} onChange={(event) => setSelected(event.target.value)}>
            <option value="">{t("catalog.choose")}</option>
            {available.map((item) => <option key={item.id} value={item.id}>
              {departments.find((d) => d.id === item.department_id)?.name} · {item.title} (#{item.id})
            </option>)}
          </Select>
        </Field>
        {choice && <>
          <p dir="auto">{choice.description || choice.responsibilities}</p>
          <p>{t("catalog.defaults")} · {t("positions.seatRange", { min: choice.min_seats, max: choice.max_seats })}</p>
          <p className={styles.muted}>{t("catalog.independent")}</p>
        </>}
      </> : <p>{t("catalog.none")}</p>}
      {error && <p role="alert" className={styles.error}>{error}</p>}
    </div>
  </Modal>;
}
