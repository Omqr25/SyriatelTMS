import { createContext, useCallback, useContext, useState } from "react";
import { useTranslation } from "react-i18next";
import { changeMatchingTerminology, downloadMatchingTerminology, getMatchingTerminology } from "../../../../Api/HrApi/matchingApi";
import Button from "../../../../components/ui/Button";
import Card from "../../../../components/ui/Card";
import { Field, Input, Select, Textarea } from "../../../../components/ui/Field";
import { matchingError, MatchingLoadError } from "./MatchingFeedback";
import useMatchingQuery from "./useMatchingQuery";
import styles from "./MatchingPlacements.module.css";

export const Terminology = createContext(null);

export function TerminologyProvider({ program, onChange, children }) {
  const load = useCallback((signal) => program ? getMatchingTerminology(program, signal) : null, [program]);
  const query = useMatchingQuery(load);
  async function save(input) {
    const result = await changeMatchingTerminology(program, input);
    if (input.action !== "preview") {
      query.refresh();
      onChange();
    }
    return result;
  }
  return <Terminology.Provider value={program ? { ...query, save, program } : null}>{children}</Terminology.Provider>;
}

function ConceptPicker({ concepts, domain, value, onChange }) {
  const { t } = useTranslation("matching");
  const [search, setSearch] = useState("");
  const options = concepts.filter((item) => item.status === "approved" && (!domain || item.domain === domain)
    && [item.en, item.ar, ...item.aliases].some((term) => term.toLowerCase().includes(search.trim().toLowerCase())));
  return <>
    <Field label={t("terms.search")}>
      <Input type="search" dir="auto" value={search} onChange={(event) => { setSearch(event.target.value); onChange(""); }} />
    </Field>
    <Field label={t("terms.concept")}>
      <Select value={value} onChange={(event) => onChange(event.target.value)}>
        <option value="">{t(options.length ? "terms.choose" : "terms.empty")}</option>
        {options.map((item) => <option value={item.id} key={item.id}>{t(`terms.${item.domain}`)} · {item.en} · {item.ar}</option>)}
      </Select>
    </Field>
  </>;
}

export function PositionTerms({ add }) {
  const { t, i18n } = useTranslation("matching");
  const context = useContext(Terminology);
  const [field, setField] = useState("required_majors");
  const [id, setId] = useState("");
  if (!context) return null;
  if (context.error) return <MatchingLoadError retry={context.refresh} />;
  if (!context.data) return <p role="status">{t("loading")}</p>;
  const concept = context.data.concepts.find((item) => item.id === id);
  return <fieldset className={styles.formGrid}>
    <legend>{t("terms.selector")}</legend>
    <p className={styles.spanForm}>{t("terms.custom")}</p>
    <Field label={t("terms.destination")}>
      <Select value={field} onChange={(event) => { setId(""); setField(event.target.value); }}>
        {["required_majors", "must_have_keywords", "required_skills", "preferred_skills", "target_majors"].map((name) =>
          <option key={name} value={name}>{t(`positions.${name}`)}</option>)}
      </Select>
    </Field>
    <ConceptPicker concepts={context.data.concepts} domain={field.endsWith("majors") ? "major" : "skill"} value={id} onChange={setId} />
    <Button variant="secondary" disabled={!concept} onClick={() => add(field, i18n.dir() === "rtl" ? concept.ar : concept.en)}>{t("terms.add")}</Button>
  </fieldset>;
}

function ChangeForm({ data, detail, onSaved }) {
  const { t } = useTranslation("matching");
  const { save } = useContext(Terminology);
  const [action, setAction] = useState("alias");
  const [concept, choose] = useState("");
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const review = detail?.case;
  const domain = review && (review.rule === "required_majors" ? "major" : "skill");
  const selected = data.concepts.find((item) => item.id === concept);
  const actions = review ? ["alias", ...(review.review_reason === "unresolved_major" ? ["exception"] : [])]
    : ["alias", "retire", "import", "restore", ...(data.exceptions.length ? ["revoke"] : [])];

  async function submit(event) {
    event.preventDefault();
    if (busy) return;
    const form = event.currentTarget;
    const values = new FormData(form);
    const body = { action, base: data.registry_version, reason: values.get("reason").trim() };
    if (review) Object.assign(body, { case_id: review.id, version: review.version, fingerprint: review.fingerprint });
    setBusy(true);
    setError("");
    try {
      if (action === "alias") {
        body.concept = concept;
        body.aliases = [values.get("label"), values.get("translation")].map((text) => text.trim()).filter(Boolean);
      }
      if (action === "retire") Object.assign(body, { concept, alias: values.get("alias") });
      if (action === "restore") body.source = values.get("source");
      if (action === "revoke") body.exception_id = values.get("exception");
      if (action === "import") {
        body.concepts = JSON.parse(values.get("snapshot"))?.concepts;
        if (!Array.isArray(body.concepts)) throw new SyntaxError();
      }
      await save(body);
      form.reset();
      choose("");
      setAction("alias");
      onSaved(action === "exception" || action === "revoke" ? "terms.reassessing" : "terms.proposed");
    } catch (failure) {
      setError(failure instanceof SyntaxError ? t("errors.registry_invalid") : matchingError(t, failure));
    } finally {
      setBusy(false);
    }
  }

  return <form onSubmit={submit}>
    <fieldset className={styles.formGrid} disabled={busy}>
      <Field label={t("terms.scope")}>
        <Select value={action} onChange={(event) => { setAction(event.target.value); choose(""); setError(""); }}>
          {actions.map((key) => <option key={key} value={key}>{t(`terms.${key}`)}</option>)}
        </Select>
      </Field>
      {["alias", "retire"].includes(action) &&
        <ConceptPicker concepts={data.concepts} domain={domain} value={concept} onChange={choose} />}
      {action === "alias" && <>
        <Field label={t("terms.label")}><Input name="label" dir="auto" required maxLength={150} /></Field>
        <Field label={t("terms.translation")}><Input name="translation" dir="auto" maxLength={150} /></Field>
      </>}
      {action === "retire" && <Field label={t("terms.label")}>
        <Select name="alias" required key={concept}><option value="">{t("terms.choose")}</option>
          {selected?.aliases.map((alias) => <option key={alias}>{alias}</option>)}</Select>
      </Field>}
      {action === "import" && <Field label={t("terms.snapshot")}><Textarea name="snapshot" required dir="ltr" rows={5} maxLength={500000} /></Field>}
      {action === "restore" && <Field label={t("terms.revision")}>
        <Select name="source" required>
          <option value="">{t("terms.choose")}</option>
          {data.history.map((entry) => <option key={entry.id}>{entry.base}</option>)}
        </Select>
      </Field>}
      {action === "exception" && <p>{t("terms.onlyPosition", { major: detail.evidence.declared, position: detail.evidence.position_title })}</p>}
      {action === "revoke" && <Field label={t("terms.exception")}>
        <Select name="exception" required><option value="">{t("terms.choose")}</option>
          {data.exceptions.map((item) => <option key={item.id} value={item.id}>{t("positionById", { id: item.position_id })} · {item.major}</option>)}</Select>
      </Field>}
      <Field label={t("terms.reason")}><Textarea name="reason" required maxLength={500} dir="auto" /></Field>
      <p className={styles.spanForm}>{t("terms.warning")}</p>
      {error && <p role="alert" className={styles.error}>{error}</p>}
      <Button type="submit" loading={busy} disabled={["alias", "retire"].includes(action) && !selected}>
        {t(["exception", "revoke"].includes(action) ? "terms.confirmPosition" : "terms.propose")}
      </Button>
    </fieldset>
  </form>;
}

function ExportRevision({ revision }) {
  const { t } = useTranslation("matching");
  const { program } = useContext(Terminology);
  const [error, setError] = useState("");
  async function download() {
    setError("");
    try {
      await downloadMatchingTerminology(program, revision);
    } catch (failure) {
      setError(matchingError(t, failure));
    }
  }
  return <>
    <Button size="sm" variant="secondary" onClick={download}>{t("terms.download")} · <bdi>{revision}</bdi></Button>
    {error && <span role="alert">{error}</span>}
  </>;
}

function Proposal({ entry, onSaved }) {
  const { t } = useTranslation("matching");
  const { save, data } = useContext(Terminology);
  const changed = entry.concepts.filter((item) => !data.concepts.some((old) => old.id === item.id && old.revision === item.revision));
  const removed = data.concepts.filter((old) => !entry.concepts.some((item) => old.id === item.id));
  const [impact, setImpact] = useState(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  async function review(action) {
    setBusy(true);
    setError("");
    try {
      const result = await save({ action, proposal: entry.id, confirmation: impact?.confirmation });
      if (action === "preview") setImpact(result);
      else onSaved("terms.published");
    } catch (failure) {
      setImpact(null);
      setError(matchingError(t, failure));
    } finally {
      setBusy(false);
    }
  }
  return <article className={styles.subsection}>
    <strong>{t(`terms.${entry.action}`)} · <bdi>{entry.revision}</bdi></strong>
    <p>{t("terms.proposer", { actor: entry.proposed_by })} · <bdi>{entry.reason}</bdi></p>
    <ul>{[...changed, ...removed].map((item) => <li key={item.id}>
      <bdi>{item.id}</bdi> · <bdi>{[item.en, item.ar, ...item.aliases].join(" · ")}</bdi>
      {(removed.includes(item) || item.status !== "approved") && <strong> · {t("terms.inactive")}</strong>}
    </li>)}</ul>
    <details><summary>{t("terms.snapshot")}</summary><pre dir="ltr">{JSON.stringify(entry.concepts, null, 2)}</pre></details>
    {entry.can_publish ? <>
      {impact && <div role="status">
        <p>{t("terms.impact", impact)}</p>
        <ul>{impact.changes.map((row, index) => <li key={index}><bdi>{row.applicant}</bdi> · <bdi>{row.position}</bdi> ·
          {t(`gate.${row.before}`)} → {t(`gate.${row.after}`)}{row.score_changed && <> · {t("terms.scoring")}</>}</li>)}</ul>
        <p>{t("terms.invalidate")}</p>
      </div>}
      <Button loading={busy} onClick={() => review(impact ? "publish" : "preview")}>{t(impact ? "terms.publish" : "terms.preview")}</Button>
    </> : <p>{t("terms.second")}</p>}
    {error && <p role="alert" className={styles.error}>{error}</p>}
  </article>;
}

export default function MatchingTerminology({ detail, onClose }) {
  const { t } = useTranslation("matching");
  const context = useContext(Terminology);
  const [notice, setNotice] = useState("");
  if (!context || (detail && (detail.case.status !== "open" || detail.pair_status !== "unresolved"
    || !["required_majors", "must_have_keywords"].includes(detail.case.rule)))) return null;
  const { data, error, refresh } = context;
  return <Card className={styles.terminology}>
    <details>
      <summary>{t(detail ? "terms.fromCase" : "terms.heading")}</summary>
      {!data && !error && <p role="status">{t("loading")}</p>}
      {error ? <MatchingLoadError retry={refresh} /> : data && <div className={styles.detail}>
        <strong>{t("terms.revision")} · <bdi>{data.registry_version}</bdi></strong>
        {notice && <p role="status">{t(notice)}</p>}
        <ChangeForm key={data.registry_version} detail={detail} data={data} onSaved={onClose || setNotice} />
        {!detail && <>
          <Button variant="secondary" onClick={refresh}>{t("refresh")}</Button>
          <h3>{t("terms.pending")}</h3>
          {!data.pending.length && <p>{t("queue.none")}</p>}
          {data.pending.map((entry) => <Proposal key={entry.id} entry={entry} onSaved={setNotice} />)}
          <details><summary>{t("terms.export")}</summary>
            <ExportRevision revision={data.registry_version} />
            <Field label={t("terms.snapshot")}><Textarea dir="ltr" rows={8} readOnly onFocus={(event) => event.target.select()}
              value={JSON.stringify({ version: data.registry_version, concepts: data.concepts }, null, 2)} /></Field>
          </details>
          <h3>{t("terms.history")}</h3>
          {data.history.map((row) => <div key={row.id}><ExportRevision revision={row.revision} />
            <p>{t(`terms.${row.action}`)} ·
            {t("terms.approved", { actor: row.approved_by, date: row.published_at })} · <bdi>{row.reason}</bdi></p></div>)}
        </>}
      </div>}
    </details>
  </Card>;
}
