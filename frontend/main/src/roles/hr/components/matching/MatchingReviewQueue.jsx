import { useEffect, useState } from "react";
import { useTranslation } from "react-i18next";
import { toast } from "react-toastify";
import { assessMatching, searchMatchingReviews } from "../../../../Api/HrApi/matchingApi";
import Badge from "../../../../components/ui/Badge";
import Button from "../../../../components/ui/Button";
import Card from "../../../../components/ui/Card";
import { Field, Input, Select } from "../../../../components/ui/Field";
import Pagination from "../../../../components/ui/Pagination";
import { MatchingLoadError, matchingError } from "./MatchingFeedback";
import MatchingReviewDialog from "./MatchingReviewDialog";
import styles from "./MatchingPlacements.module.css";

const rules = ["required_majors", "must_have_keywords", "min_gpa", "min_year_of_study", "allowed_cities", "requires_full_time_commitment"];
const tones = { open: "amber", approved: "green", declined: "red" };
const initial = { position_id: "", rule: "", status: "", search: "", page: 1, per_page: 10 };

function focusNotice(element) { element?.focus(); }

function validatePage({ status, counts, pagination, cases }, filters) {
  const keys = ["pairs", "review_pairs", "eligible", "ineligible", "approved", "declined", "unresolved", "open_rules", "affected_applicants"];
  if (status !== "completed" || !Array.isArray(cases)
    || !keys.every((key) => Number.isInteger(counts?.[key]) && counts[key] >= 0)
    || !counts.pairs || counts.pairs !== counts.eligible + counts.ineligible + counts.review_pairs
    || counts.review_pairs !== counts.unresolved + counts.approved + counts.declined
    || counts.open_rules < counts.unresolved || counts.affected_applicants > counts.unresolved
    || Boolean(counts.unresolved) !== Boolean(counts.affected_applicants)
    || Boolean(counts.unresolved) !== Boolean(counts.open_rules)
    || !Number.isInteger(pagination?.total) || pagination.total < 0 || pagination.current_page !== filters.page
    || pagination.last_page !== Math.max(1, Math.ceil(pagination.total / filters.per_page))) {
    throw new Error("Invalid review response");
  }
  const filtered = filters.status || filters.position_id || filters.rule || filters.search;
  const remaining = Math.max(0, pagination.total - (filters.page - 1) * filters.per_page);
  if (cases.length !== Math.min(filters.per_page, remaining)
    || (!filtered && pagination.total < counts.open_rules + counts.approved + counts.declined)
    || cases.some((row) => !rules.includes(row.rule) || !Object.hasOwn(tones, row.status))) {
    throw new Error("Incomplete review page");
  }
}

function ReviewFilters({ positions, filters, onChange }) {
  const { t } = useTranslation("matching");
  const [search, setSearch] = useState(filters.search);
  const select = (key) => ({
    value: filters[key], onChange: (event) => onChange({ ...filters, search: search.trim(), [key]: event.target.value, page: 1 }),
  });
  return (
    <form className={styles.filters} onSubmit={(event) => {
      event.preventDefault();
      onChange({ ...filters, search: search.trim(), page: 1 });
    }}>
      <Field label={t("queue.position")}>
        <Select {...select("position_id")}>
          <option value="">{t("queue.all")}</option>
          {positions.map((position) => <option key={position.id} value={position.id}>{position.title} · {position.id}</option>)}
        </Select>
      </Field>
      <Field label={t("queue.rule")}>
        <Select {...select("rule")}>
          <option value="">{t("queue.all")}</option>
          {rules.map((rule) => <option key={rule} value={rule}>{t(`positions.${rule}`)}</option>)}
        </Select>
      </Field>
      <Field label={t("queue.status")}>
        <Select {...select("status")}>
          <option value="">{t("queue.all")}</option>
          {Object.keys(tones).map((key) => <option key={key} value={key}>{t(`queue.${key}`)}</option>)}
        </Select>
      </Field>
      <Field label={t("queue.search")}>
        <Input type="search" value={search} dir="auto" maxLength={100} onChange={(event) => setSearch(event.target.value)} />
      </Field>
      <div className={styles.controls}>
        <Button type="submit" size="sm">{t("queue.find")}</Button>
        <Button variant="secondary" size="sm" onClick={() => { setSearch(""); onChange({ ...initial }); }}>{t("queue.clear")}</Button>
      </div>
    </form>
  );
}

export default function MatchingReviewQueue({ program, positions, revision, onLocks }) {
  const { t, i18n } = useTranslation("matching");
  const number = new Intl.NumberFormat(i18n.language);
  const [filters, setFilters] = useState(initial);
  const [result, setResult] = useState({});
  const [selected, setSelected] = useState(null);
  const [notice, setNotice] = useState("");

  useEffect(() => {
    const request = new AbortController();
    let timer;
    async function load() {
      try {
        const data = await searchMatchingReviews(program.id, filters, request.signal);
        if (request.signal.aborted) return;
        if (data?.status === "queued") {
          setResult({ pending: true });
          timer = setTimeout(load, 4000);
          return;
        }
        validatePage(data, filters);
        if (filters.page > data.pagination.last_page) {
          setFilters({ ...filters, page: data.pagination.last_page });
          return;
        }
        setResult({ data });
      } catch (error) {
        if (!request.signal.aborted) setResult({ error });
      }
    }
    setResult({});
    load();
    return () => { request.abort(); clearTimeout(timer); };
  }, [program.id, filters, revision]);

  async function assess() {
    setNotice("");
    setResult({});
    try {
      const queued = await assessMatching(program.id);
      if (queued?.status !== "queued") throw new Error("Invalid assessment response");
      setFilters((current) => ({ ...current, page: 1 }));
    } catch (error) {
      setResult({ error, startFailed: true });
    }
  }

  const { data, error, pending } = result;
  const reason = error?.response?.data?.data?.reason;
  const loading = !data && !error;
  return (
    <Card className={styles.section}>
      <div className={styles.sectionHeader}>
        <h2>{t("queue.heading")}</h2>
        <div className={styles.controls}>
          <Button variant="secondary" size="sm" onClick={onLocks}>{t("queue.locks")}</Button>
          <Button size="sm" disabled={loading} onClick={assess}>{t("queue.assess")}</Button>
        </div>
      </div>
      <p className={styles.muted}>{t("queue.hint")}</p>
      {notice && <p role={notice === "queue.saved" || notice.startsWith("terms.") ? "status" : "alert"} className={styles.banner}
        tabIndex={-1} ref={focusNotice}>{t(notice)}</p>}
      {positions.error && <MatchingLoadError retry={positions.refresh} />}
      <ReviewFilters filters={filters} positions={positions.data ?? []} onChange={(next) => { setFilters(next); setNotice(""); }} />
      {loading && <p role="status">{t(pending ? "queue.pending" : "queue.loading")}</p>}
      {error && (
        <div role="alert" className={styles.banner}>
          {reason ? matchingError(t, error) : t(result.startFailed ? "queue.startFailed" : "queue.failure")}
          <Button size="sm" variant="secondary" onClick={() => setFilters({ ...filters })}>{t("retry")}</Button>
        </div>
      )}
      {data && (
        <>
          <h3>{t("queue.cycleTotals")}</h3>
          <div className={styles.metrics}>
            {["affected_applicants", "unresolved", "open_rules", "approved", "declined"].map((key) => (
              <div key={key}><span>{t(`queue.counts.${key}`)}</span><strong>{number.format(data.counts[key])}</strong></div>
            ))}
          </div>
          <p role="status">{t("queue.results", { value: number.format(data.pagination.total) })}
            {filters.search && <> · <bdi>{filters.search}</bdi></>}
          </p>
          {!data.cases.length && <p className={styles.banner}>{t(data.counts.review_pairs ? "queue.noMatches" : "queue.empty")}</p>}
          {data.cases.map((row) => (
            <article key={row.id} className={styles.reviewRow}>
              <div className={styles.rowMeta}>
                <strong><bdi>{row.applicant}</bdi> · {t("applicationById", { id: row.application_id })}</strong>
                <bdi>{row.position_title}</bdi>
                {row.last_suggestion && <small>{t("queue.suggestion")} <bdi>{row.last_suggestion}</bdi></small>}
              </div>
              <div className={styles.rowMeta}>
                <span>{t(`positions.${row.rule}`)} {row.keyword_index != null && number.format(row.keyword_index + 1)}</span>
                <Badge tone={tones[row.status]}>{t(`queue.${row.status}`)}</Badge>
                {row.status === "open" && row.pair_status === "declined" && <small>{t("queue.inactive")}</small>}
              </div>
              <Button size="sm" variant="secondary" onClick={() => { setNotice(""); setSelected(row); }}>{t("queue.inspect")}</Button>
            </article>
          ))}
          <Pagination currentPage={filters.page} totalPages={data.pagination.last_page}
            onPageChange={(page) => setFilters({ ...filters, page })} />
        </>
      )}
      {selected && <MatchingReviewDialog program={program} row={selected} onClose={(message) => {
        setSelected(null);
        if (message) {
          setNotice(message);
          if (message === "queue.saved" || message.startsWith("terms.")) toast.success(t(message));
          else toast.error(t(message));
          setFilters({ ...filters });
        }
      }} />}
    </Card>
  );
}
