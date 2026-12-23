import { useCallback, useState } from "react";
import { useTranslation } from "react-i18next";
import { Archive, Eye, Pencil, Plus } from "lucide-react";
import { archiveDefinition, getPositionDefinitions, saveDefinition } from "../../../../Api/HrApi/matchingApi";
import Badge from "../../../../components/ui/Badge";
import Button from "../../../../components/ui/Button";
import Card from "../../../../components/ui/Card";
import Modal from "../../../../components/ui/Modal";
import PositionTable from "./PositionTable";
import TableActionButton from "../../../../components/ui/TableActionButton";
import { MatchingLoadError, matchingError } from "./MatchingFeedback";
import MatchingPositionEditor from "./MatchingPositionEditor";
import useMatchingQuery from "./useMatchingQuery";
import styles from "./MatchingPlacements.module.css";

export default function DepartmentPositions({ department, onBack, onEdit }) {
  const { t, i18n } = useTranslation("matching");
  const load = useCallback((signal) => getPositionDefinitions(department.id, signal), [department.id]);
  const query = useMatchingQuery(load);
  const [editor, setEditor] = useState(null);
  const [retiring, setRetiring] = useState(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  async function save(fields) {
    await saveDefinition(editor.row, fields, i18n.language);
    setEditor(null);
    query.refresh();
  }

  async function archive() {
    setBusy(true);
    try {
      await archiveDefinition(retiring, i18n.language);
      setRetiring(null);
      query.refresh();
    } catch (failure) {
      setError(matchingError(t, failure));
    } finally {
      setBusy(false);
    }
  }

  const columns = [
    { key: "title", header: t("positions.title"), render: (row) => <bdi>{row.title}</bdi> },
    { key: "seats", sortValue: row => `${row.min_seats}–${row.max_seats}`, header: t("catalog.defaults"), render: (row) =>
      t("positions.seatRange", { min: row.min_seats, max: row.max_seats }) },
    { key: "revision", header: t("catalog.version"), render: (row) => row.revision },
    { key: "state", sortValue: row => t(row.archived_at ? "catalog.archived" : "catalog.active"), header: t("catalog.status"), render: (row) =>
      <Badge tone={row.archived_at ? "neutral" : "green"}>{t(row.archived_at ? "catalog.archived" : "catalog.active")}</Badge> },
    { key: "actions", header: t("actions"), render: (row) => (
      <div className={styles.controls}>
        <TableActionButton disabled={Boolean(query.refreshing)} icon={Eye} label={t("positions.view")} onClick={() => setEditor({ row, view: true })} />
        {!row.archived_at && <>
          <TableActionButton disabled={Boolean(query.refreshing)} icon={Pencil} label={t("positions.edit")} onClick={() => setEditor({ row })} />
          <TableActionButton disabled={Boolean(query.refreshing)} icon={Archive} label={t("catalog.archive")} onClick={() => { setError(""); setRetiring(row); }} />
        </>}
      </div>
    ) },
  ];

  return <div className={styles.page}>
    <div className={styles.sectionHeader}>
      <Button variant="secondary" onClick={onBack}>{t("catalog.back")}</Button>
      <Button variant="secondary" icon={Pencil} onClick={onEdit}>{t("catalog.editDepartment")}</Button>
    </div>
    <Card className={styles.section}>
      <div className={styles.sectionHeader}>
        <h2><bdi>{department.name}</bdi> · <bdi>{department.location}</bdi></h2>
        <Button icon={Plus} onClick={() => setEditor({})}>{t("positions.add")}</Button>
      </div>
      {department.description && <p dir="auto" className={styles.muted}>{department.description}</p>}
      <h3>{t("catalog.heading")}</h3>
      {query.error ? <MatchingLoadError retry={query.refresh} /> :
        <PositionTable columns={columns} rows={query.data ?? []} emptyText={t(query.loading ? "loading" : "catalog.empty")} />}
    </Card>
    {editor && <MatchingPositionEditor catalog position={editor.row} departments={[department]} readOnly={editor.view}
      onClose={() => setEditor(null)} onSave={save} />}
    {retiring && <Modal size="small" title={t("catalog.archive")} onClose={() => !busy && setRetiring(null)}
      footer={<>
        <Button variant="secondary" disabled={busy} onClick={() => setRetiring(null)}>{t("common:action.cancel")}</Button>
        <Button variant="danger" loading={busy} onClick={archive}>{t("catalog.archive")}</Button>
      </>}>
      <p>{t("catalog.confirmArchive", { title: retiring.title })}</p>
      {error && <p role="alert" className={styles.error}>{error}</p>}
    </Modal>}
  </div>;
}
