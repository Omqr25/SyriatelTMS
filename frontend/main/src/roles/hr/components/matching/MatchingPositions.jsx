import { Field, Input, Select } from "../../../../components/ui/Field";
import PositionCatalogDialog from "./PositionCatalogDialog";
import Badge from "../../../../components/ui/Badge";
import TableActionButton from "../../../../components/ui/TableActionButton";
import { useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import { Users, Eye, Pencil, Trash2, Plus, RefreshCw, GitCompare, Power, PowerOff } from "lucide-react";
import { getDepartmentsApi } from "../../../../Api/HrApi/departmentsApi";
import { deleteMatchingPosition, retryPositionEmbedding, saveMatchingPosition } from "../../../../Api/HrApi/matchingApi";
import Button from "../../../../components/ui/Button";
import Card from "../../../../components/ui/Card";
import Modal from "../../../../components/ui/Modal";
import PositionApplicants from "./PositionApplicants";
import PositionTable from "./PositionTable";
import { MatchingLoadError, MatchingStatus, matchingError } from "./MatchingFeedback";
import MatchingPositionEditor from "./MatchingPositionEditor";
import useMatchingQuery from "./useMatchingQuery";
import styles from "./MatchingPlacements.module.css";

export default function MatchingPositions({ program, query, enabled, canRecruit, readOnly, onChange }) {
  const { t, i18n } = useTranslation("matching");
  const departmentQuery = useMatchingQuery(getDepartmentsApi);
  const departments = departmentQuery.data?.data ?? [];
  const [search, setSearch] = useState("");
  const [department, setDepartment] = useState("");
  const [status, setStatus] = useState("");
  const term = search.trim().toLowerCase();
  const names = new Map(departments.map((entry) => [String(entry.id), entry.name]));
  const rows = (query.data ?? []).filter((row) =>
    (!department || String(row.department_id) === department) &&
    (!status || (row.enabled === false ? "disabled" : "enabled") === status) &&
    (!term || [row.title, row.department_name ?? names.get(String(row.department_id))]
      .some((value) => value?.toLowerCase().includes(term)))
  ).sort((a, b) => Number(a.enabled === false) - Number(b.enabled === false));
  const [ranking, setRanking] = useState(null);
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
  const departmentName = row => row.department_name
    ?? departments.find((entry) => String(entry.id) === String(row.department_id))?.name
    ?? t("positions.departmentById", { id: number.format(row.department_id) });
  const columns = [
    { key: "title", header: t("positions.title"), render: (row) => (
      <div className={styles.rowMeta} data-disabled={row.enabled === false || undefined}>
        <bdi>{row.title}</bdi>
        {row.enabled === false && <Badge tone="red">{t("catalog.disabled")}</Badge>}
        {row.definition && <span className={styles.muted}>
          {t(row.definition.archived_at ? "catalog.retired" : row.definition.revision > row.definition_revision
            ? "catalog.newRevision" : "catalog.version")} · {row.definition_revision}
        </span>}
      </div>
    ) },
    {
      key: "department_id", sortValue: departmentName, header: t("positions.department"), render: (row) => (
        <bdi>{departmentName(row)}</bdi>
      ),
    },
    {
      key: "seats", sortValue: row => `${row.min_seats}–${row.max_seats}`, compact: true, header: t("positions.seats"), render: (row) => (
        <div className={styles.rowMeta}>
          {t("positions.seatRange", { min: number.format(row.min_seats), max: number.format(row.max_seats) })}
          {row.reserved_seats != null && <span className={styles.muted}>{t("ranking.seats", {
            reserved: number.format(row.reserved_seats), remaining: number.format(row.max_seats - row.reserved_seats - (row.locked_seats ?? 0)),
          })}</span>}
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
          {canRecruit && row.enabled !== false && (
            <TableActionButton icon={Users} label={t("ranking.open", { title: row.title })}
              disabled={!enabled || updating} onClick={() => setRanking(row)} />
          )}
          <TableActionButton icon={readOnly ? Eye : Pencil} label={t(readOnly ? "positions.view" : "positions.edit")}
            disabled={updating} onClick={() => setEditor({ position: row })} />
          {!readOnly && (
            <>
              <TableActionButton icon={RefreshCw} label={t(row.embedding_status === "completed" ? "positions.reindex" : "positions.retryIndexing")}
                disabled={!enabled || updating} loading={busy === `retry-${row.id}`} onClick={() => retry(row)} />
              <TableActionButton icon={row.enabled === false ? Power : PowerOff} variant={row.enabled === false ? "success" : "danger"}
                label={t(row.enabled === false ? "catalog.enable" : "catalog.disable")}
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
          <Button variant="secondary" icon={Plus} disabled={!departments.length || query.loading || query.error} onClick={() => setEditor({})}>{t("positions.add")}</Button>
        </div>}
      </div>
      <div className={styles.filters}>
        <Field label={t("catalog.search")}>
          <Input type="search" value={search} onChange={(event) => setSearch(event.target.value)} />
        </Field>
        <Field label={t("positions.department")}>
          <Select value={department} onChange={(event) => setDepartment(event.target.value)}>
            <option value="">{t("catalog.all")}</option>
            {departments.map((item) => <option key={item.id} value={item.id}>{item.name}</option>)}
          </Select>
        </Field>
        <Field label={t("catalog.status")}>
          <Select value={status} onChange={(event) => setStatus(event.target.value)}>
            <option value="">{t("catalog.all")}</option>
            <option value="enabled">{t("catalog.enabled")}</option>
            <option value="disabled">{t("catalog.disabled")}</option>
          </Select>
        </Field>
      </div>
      {query.error && <MatchingLoadError retry={query.refresh} />}
      {departmentQuery.error && <MatchingLoadError retry={departmentQuery.refresh} />}
      {!departmentQuery.loading && !departmentQuery.error && !departments.length && !readOnly && (
        <p className={styles.muted}>{t("positions.noDepartments")}</p>
      )}
      {error && <p role="alert" className={styles.error}>{error}</p>}
      {(!query.error || query.data) && <PositionTable key={JSON.stringify([program, term, department, status])} columns={columns} rows={rows} emptyText={t(query.loading ? "loading" : term || status || department ? "catalog.noResults" : "positions.empty")} />}
      {ranking && canRecruit && <PositionApplicants program={program} position={ranking} onClose={() => setRanking(null)} />}
      {catalog && <PositionCatalogDialog program={program} position={catalog.position} onClose={() => setCatalog(null)} onChange={onChange} />}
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
