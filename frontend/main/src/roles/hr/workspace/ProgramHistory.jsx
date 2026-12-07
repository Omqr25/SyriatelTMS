import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { useTranslation } from "react-i18next";
import api from "../../../Api/axios";
import Button from "../../../components/ui/Button";
import Card from "../../../components/ui/Card";
import { Input, Select } from "../../../components/ui/Field";
import Loading from "../../../components/ui/Loading";
import Pagination from "../../../components/ui/Pagination";
import Table from "../../../components/ui/Table";
import styles from "./Workspace.module.css";

const sections = ["applicants", "interviews", "trainees", "evaluations", "attendance", "leave", "announcements", "surveys", "certificates"];
export default function ProgramHistory({ program, initial = "applicants" }) {
  const { t, i18n } = useTranslation("hr");
  const [kind, setKind] = useState(initial);
  const [search, setSearch] = useState("");
  const [page, setPage] = useState(1);
  const [direction, setDirection] = useState("desc");
  const [result, setResult] = useState(null);
  const [failure, setFailure] = useState(false);
  const [retry, setRetry] = useState(0);
  const [detail, setDetail] = useState(null);
  const key = `${program.id}:${kind}:${page}:${search}:${direction}`;

  useEffect(() => {
    const controller = new AbortController();
    const timer = setTimeout(() => {
      api.get(`dashboard/hr/programs/${program.id}/history/${kind}`, {
        signal: controller.signal, params: { page, search, direction },
      }).then(({ data }) => {
        if (!controller.signal.aborted) { setResult({ key, data }); setFailure(false); }
      }).catch(() => {
        if (!controller.signal.aborted) setFailure(true);
      });
    }, search ? 220 : 0);
    return () => { clearTimeout(timer); controller.abort(); };
  }, [program.id, kind, page, search, direction, key, retry]);

  const date = new Intl.DateTimeFormat(i18n.language, { dateStyle: "medium", timeZone: "Asia/Damascus" });
  const rows = result?.key === key ? result.data : null;
  const context = `training_program_id=${program.id}`;
  return <section className={styles.stack}>
    <Card className={styles.stack}>
      <h2>{t("workspace.archive")}</h2>
      <p>{t("workspace.historyHint")}</p>
      <div className={styles.links}>
        <Link to={`/hr/reports?${context}`}>{t("nav.reports")}</Link>
        {program.lifecycle_phase === "completed" && (
          <Link to={`/hr/certificates?tab=issuance&program=${program.id}&${context}`}>{t("workspace.issueCertificates")}</Link>
        )}
        <Link to={`/hr/certificates?tab=archive&archiveProgram=${program.id}&${context}`}>{t("certificates:archive.open")}</Link>
      </div>
      <div className={styles.controls}>
        <Select aria-label={t("workspace.records")} value={kind} onChange={(event) => {
          setKind(event.target.value); setPage(1); setDetail(null); setFailure(false);
        }}>{sections.map((entry) => <option key={entry} value={entry}>{t(`workspace.record.${entry}`)}</option>)}</Select>
        <Input type="search" aria-label={t("workspace.search")} placeholder={t("workspace.search")} value={search}
          onChange={(event) => { setSearch(event.target.value); setPage(1); setFailure(false); }} />
        <Select aria-label={t("workspace.sort")} value={direction} onChange={(event) => {
          setDirection(event.target.value); setPage(1); setFailure(false);
        }}>
          <option value="desc">{t("workspace.newest")}</option>
          <option value="asc">{t("workspace.oldest")}</option>
        </Select>
      </div>
    </Card>
    {failure ? <Card role="alert">{t("workspace.loadError")} <Button onClick={() => {
      setFailure(false); setRetry((value) => value + 1);
    }}>{t("dashboard.retry")}</Button></Card> : !rows ? <Loading /> : <>
      <Table rows={rows.data} emptyText={t("workspace.noRecords")} columns={[
        { key: "name", header: t("common:label.name") },
        { key: "status", header: t("common:label.status"), render: (row) => row.status == null ? "—"
          : t(`workspace.status.${row.status}`, { defaultValue: row.status }) },
        { key: "date", header: t("workspace.date"), render: (row) => row.date ? date.format(new Date(row.date)) : "—" },
        { key: "details", header: t("workspace.details"), render: (row) => {
          if (kind === "surveys") return <Link to={`/hr/content?tab=surveys&survey=${row.id}&${context}`}>{t("workspace.results")}</Link>;
          if (!row.details) return "—";
          return <Button variant="secondary" onClick={() => setDetail(row)}>{t("workspace.details")}</Button>;
        } },
      ]} />
      {detail?.details && <Card className={styles.detail}>
        <div className={styles.heading}><strong>{detail.name}</strong>
          <Button variant="secondary" onClick={() => setDetail(null)}>{t("workspace.close")}</Button></div>
        <dl>{Object.entries(detail.details).filter(([, value]) => value != null).map(([field, value]) => (
          <div key={field}><dt>{t(`workspace.detail.${field}`)}</dt><dd>{value}</dd></div>
        ))}</dl>
      </Card>}
      <Pagination currentPage={rows.current_page} totalPages={rows.last_page} onPageChange={setPage} />
    </>}
  </section>;
}
