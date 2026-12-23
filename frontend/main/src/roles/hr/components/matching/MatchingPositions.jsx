import PositionCatalogDialog from "./PositionCatalogDialog";
import Badge from "../../../../components/ui/Badge";
import TableActionButton from "../../../../components/ui/TableActionButton";
import { useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import { Eye, Pencil, Trash2, Plus, RefreshCw, GitCompare, Power, ListPlus } from "lucide-react";
import { getDepartmentsApi } from "../../../../Api/HrApi/departmentsApi";
import { deleteMatchingPosition, retryPositionEmbedding, saveMatchingPosition } from "../../../../Api/HrApi/matchingApi";
import Button from "../../../../components/ui/Button";
import Card from "../../../../components/ui/Card";
import Modal from "../../../../components/ui/Modal";
import PositionTable from "./PositionTable";
import { MatchingLoadError, MatchingStatus, matchingError } from "./MatchingFeedback";
import MatchingPositionEditor from "./MatchingPositionEditor";
import useMatchingQuery from "./useMatchingQuery";
import styles from "./MatchingPlacements.module.css";

export default function MatchingPositions({ program, query, enabled, readOnly, onChange }) {
  const { t, i18n } = useTranslation("matching");
  const departmentQuery = useMatchingQuery(getDepartmentsApi);
  const departments = departmentQuery.data?.data ?? [];
  const [editor, setEditor] = useState(null);
  const [catalog, setCatalog] = useState(null);
  const [removing, setRemoving] = useState(null);
  const [busy, setBusy] = useState("");
  const [error, setError] = useState("");
  const [deleteError, setDeleteError] = useState("");

  async function save(payload) {
    await saveMatchingPosition(program, editor.position?.id, { ...payload, expected_revision: editor.position?.revision }, i18n.language);
    setEditor(null);
    onChange();
  }

  async function toggle(row) {
    setError("");
    setBusy("toggle");
    try {
      await saveMatchingPosition(program, row.id, {
        enabled: row.enabled === false, expected_revision: row.revision,
      }, i18n.language);
      onChange();
    } catch (failure) {
      setError(matchingError(t, failure));
    } finally {
      setBusy("");
    }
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

  const updating = Boolean(busy || query.refreshing);
  const number = new Intl.NumberFormat(i18n.language);
  const columns = [
    { key: "title", header: t("positions.title"), render: (row) => (
      <div className={styles.rowMeta}>
        <bdi>{row.title}</bdi>
        {row.enabled === false && <Badge>{t("catalog.disabled")}</Badge>}
        {row.definition && <span className={styles.muted}>
          {t(row.definition.archived_at ? "catalog.retired" : row.definition.revision > row.definition_revision
            ? "catalog.newRevision" : "catalog.version")} · {row.definition_revision}
        </span>}
      </div>
    ) },
    {
      key: "department_id", header: t("positions.department"), render: (row) => (
        <bdi>{row.department_name
          ?? departments.find((entry) => String(entry.id) === String(row.department_id))?.name
          ?? t("positions.departmentById", { id: number.format(row.department_id) })}</bdi>
      ),
    },
    {
      key: "seats", compact: true, header: t("positions.seats"), render: (row) => (
        <div className={styles.rowMeta}>
          {t("positions.seatRange", { min: number.format(row.min_seats), max: number.format(row.max_seats) })}
          {row.position_definition_id && <span className={styles.muted}>
            {row.inherited_min_seats === row.min_seats && row.inherited_max_seats === row.max_seats
              ? t("catalog.inherited") : t("catalog.override", { min: row.inherited_min_seats, max: row.inherited_max_seats })}
          </span>}
        </div>
      ),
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
            disabled={updating} onClick={() => setEditor({ position: row })} />
          {!readOnly && (
            <>
              <TableActionButton icon={RefreshCw} label={t(row.embedding_status === "completed" ? "positions.reindex" : "positions.retryIndexing")}
                disabled={!enabled || updating} loading={busy === `retry-${row.id}`} onClick={() => retry(row)} />
              <TableActionButton icon={Power} label={t(row.enabled === false ? "catalog.enable" : "catalog.disable")}
                disabled={updating} onClick={() => toggle(row)} />
              {row.position_definition_id && !row.definition?.archived_at &&
                <TableActionButton icon={GitCompare} label={t("catalog.preview")} disabled={updating} onClick={() => setCatalog({ position: row })} />}
              {!row.position_definition_id && <TableActionButton icon={Trash2} variant="danger" label={t("positions.remove")} disabled={updating} onClick={() => {
                setDeleteError("");
                setRemoving(row);
              }} />}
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
        {!readOnly && <div className={styles.controls}>
          <Button icon={ListPlus} disabled={Boolean(updating || query.loading || query.error)} onClick={() => setCatalog({})}>{t("catalog.add")}</Button>
          <Button variant="secondary" icon={Plus} disabled={!departments.length || query.loading || query.error} onClick={() => setEditor({})}>{t("positions.add")}</Button>
        </div>}
      </div>
      {query.error && <MatchingLoadError retry={query.refresh} />}
      {departmentQuery.error && <MatchingLoadError retry={departmentQuery.refresh} />}
      {!departmentQuery.loading && !departmentQuery.error && !departments.length && !readOnly && (
        <p className={styles.muted}>{t("positions.noDepartments")}</p>
      )}
      {error && <p role="alert" className={styles.error}>{error}</p>}
      {(!query.error || query.data) && <PositionTable key={program} columns={columns} rows={query.data ?? []} emptyText={t(query.loading ? "loading" : "positions.empty")} />}
      {catalog && <PositionCatalogDialog program={program} position={catalog.position} departments={departments}
        rows={query.data ?? []} onClose={() => setCatalog(null)} onChange={onChange} />}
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
