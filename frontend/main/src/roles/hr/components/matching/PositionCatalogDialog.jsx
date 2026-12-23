import { useCallback, useState } from "react";
import { useTranslation } from "react-i18next";
import { previewPosition, syncPosition } from "../../../../Api/HrApi/matchingApi";
import Button from "../../../../components/ui/Button";
import Modal from "../../../../components/ui/Modal";
import { MatchingLoadError, matchingError } from "./MatchingFeedback";
import useMatchingQuery from "./useMatchingQuery";
import styles from "./MatchingPlacements.module.css";

export default function PositionCatalogDialog({ program, position, onClose, onChange }) {
  const { t, i18n } = useTranslation("matching");
  const language = i18n.language;
  const load = useCallback(() => previewPosition(program, position.id, language), [program, position.id, language]);
  const query = useMatchingQuery(load);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const changes = Object.entries(query.data?.changes ?? {});
  const canSubmit = !query.error && query.data?.confirmation &&
    (changes.length || query.data.revision !== position.definition_revision);

  async function submit() {
    setBusy(true);
    try {
      await syncPosition(program, position.id, query.data.confirmation, language);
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

  return <Modal title={t("catalog.preview")} onClose={() => !busy && onClose()}
    footer={<>
      <Button variant="secondary" disabled={busy} onClick={onClose}>{t("common:action.cancel")}</Button>
      <Button disabled={!canSubmit || Boolean(error)} loading={busy} onClick={submit}>
        {t("catalog.apply")}
      </Button>
    </>}>
    <div className={styles.section}>
      {query.error ? <MatchingLoadError retry={query.refresh} /> : query.loading ? <p>{t("loading")}</p> : <>
        <h3><bdi>{position.title}</bdi> · {t("catalog.version")} {query.data.revision}</h3>
        <p className={styles.muted}>{t(changes.length ? "catalog.replace" : "catalog.identical")}</p>
        {changes.map(([field, values]) => <div key={field} className={styles.diff}>
          <strong>{t(`positions.${field}`)}</strong>
          <div>{t("catalog.current")} · <bdi>{display(field, values.before)}</bdi></div>
          <div>{t("catalog.proposed")} · <bdi>{display(field, values.after)}</bdi></div>
        </div>)}
      </>}
      {error && <p role="alert" className={styles.error}>{error}</p>}
    </div>
  </Modal>;
}
