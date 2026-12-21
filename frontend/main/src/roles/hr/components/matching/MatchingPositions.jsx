import TableActionButton from "../../../../components/ui/TableActionButton";
import { useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import { Eye, Pencil, Trash2, Plus, RefreshCw } from "lucide-react";
import { getDepartmentsApi } from "../../../../Api/HrApi/departmentsApi";
import { deleteMatchingPosition, retryPositionEmbedding, saveMatchingPosition } from "../../../../Api/HrApi/matchingApi";
import Button from "../../../../components/ui/Button";
import Card from "../../../../components/ui/Card";
import Modal from "../../../../components/ui/Modal";
import PaginatedTable from "../../../../components/ui/PaginatedTable";
import { MatchingLoadError, MatchingStatus, matchingError } from "./MatchingFeedback";
import MatchingPositionEditor from "./MatchingPositionEditor";
import useMatchingQuery from "./useMatchingQuery";
import styles from "./MatchingPlacements.module.css";

export default function MatchingPositions({ program, query, enabled, readOnly, onChange }) {
  const { t, i18n } = useTranslation("matching");
  const departmentQuery = useMatchingQuery(getDepartmentsApi);
  const departments = departmentQuery.data?.data ?? [];
  const [editor, setEditor] = useState(null);
  const [removing, setRemoving] = useState(null);
  const [busy, setBusy] = useState("");
  const [error, setError] = useState("");
  const [deleteError, setDeleteError] = useState("");

  async function save(payload) {
    await saveMatchingPosition(program, editor.position?.id, payload, i18n.language);
    setEditor(null);
    onChange();
  }

  async function retry(row) {
    setError("");
    setBusy(`retry-${row.id}`);
    try {
      await retryPositionEmbedding(program, row.id, i18n.language);
      onChange();
    } catch (failure) {
      const message = matchingError(t, failure);
      setError(message);
      toast.error(message);
    } finally {
      setBusy("");
    }
  }

  async function remove() {
    setDeleteError("");
    setBusy("delete");
    try {
      await deleteMatchingPosition(program, removing.id, i18n.language);
      setRemoving(null);
      onChange();
    } catch (failure) {
      const message = matchingError(t, failure);
      setDeleteError(message);
      toast.error(message);
    } finally {
      setBusy("");
    }
  }

  const number = new Intl.NumberFormat(i18n.language);
  const columns = [
    { key: "title", header: t("positions.title"), render: (row) => <bdi>{row.title}</bdi> },
    {
      key: "department_id", header: t("positions.department"), render: (row) => (
        <bdi>{row.department_name
          ?? departments.find((entry) => String(entry.id) === String(row.department_id))?.name
          ?? t("positions.departmentById", { id: number.format(row.department_id) })}</bdi>
      ),
    },
    {
      key: "seats", compact: true, header: t("positions.seats"), render: (row) => t("positions.seatRange", {
        min: number.format(row.min_seats), max: number.format(row.max_seats),
      }),
    },
    {
      key: "embedding_status", compact: true, header: t("positions.indexing"), render: (row) => (
        <div className={styles.rowMeta}>
          <MatchingStatus status={row.embedding_status} namespace="positions.status" />
          {row.embedding_error && <span className={styles.muted}>{t("positions.indexingFailed")}</span>}
        </div>
      ),
    },
    {
      key: "actions", align: "center", compact: true, header: t("actions"), render: (row) => (
        <div className={styles.controls}>
          <TableActionButton icon={readOnly ? Eye : Pencil} label={t(readOnly ? "positions.view" : "positions.edit")}
            onClick={() => setEditor({ position: row })} />
          {!readOnly && (
            <>
              <TableActionButton icon={RefreshCw} label={t(row.embedding_status === "completed" ? "positions.reindex" : "positions.retryIndexing")}
                disabled={!enabled || Boolean(busy)} loading={busy === `retry-${row.id}`} onClick={() => retry(row)} />
              <TableActionButton icon={Trash2} variant="danger" label={t("positions.remove")} disabled={Boolean(busy)} onClick={() => {
                setDeleteError("");
                setRemoving(row);
              }} />
            </>
          )}
        </div>
      ),
    },
  ];

  return (
    <Card className={styles.section}>
      <div className={styles.sectionHeader}>
        <h2>{t("positions.heading")}</h2>
        {!readOnly && <Button icon={Plus} disabled={!departments.length || query.loading || query.error} onClick={() => setEditor({})}>{t("positions.add")}</Button>}
      </div>
      {query.error && <MatchingLoadError retry={query.refresh} />}
      {departmentQuery.error && <MatchingLoadError retry={departmentQuery.refresh} />}
      {!departmentQuery.loading && !departmentQuery.error && !departments.length && !readOnly && (
        <p className={styles.muted}>{t("positions.noDepartments")}</p>
      )}
      {error && <p role="alert" className={styles.error}>{error}</p>}
      {(!query.error || query.data) && <PaginatedTable key={program} columns={columns} rows={query.data ?? []} emptyText={t(query.loading ? "loading" : "positions.empty")} />}
      {editor && (
        <MatchingPositionEditor position={editor.position} departments={departments} readOnly={readOnly} onSave={save} onClose={() => setEditor(null)} />
      )}
      {removing && (
        <Modal size="small" title={t("positions.remove")} onClose={() => !busy && setRemoving(null)}
          footer={
            <>
              <Button variant="secondary" disabled={Boolean(busy)} onClick={() => setRemoving(null)}>{t("common:action.cancel")}</Button>
              <Button variant="danger" loading={Boolean(busy)} onClick={remove}>{t("positions.remove")}</Button>
            </>
          }
        >
          <p>{t("positions.confirmDelete", { title: removing.title })}</p>
          {deleteError && <p role="alert" className={styles.error}>{deleteError}</p>}
        </Modal>
      )}
    </Card>
  );
}
