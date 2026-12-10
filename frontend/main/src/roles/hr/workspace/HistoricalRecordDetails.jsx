import { useEffect, useState } from "react";
import { Archive, MapPin } from "lucide-react";
import { Link } from "react-router-dom";
import { useTranslation } from "react-i18next";
import Badge from "../../../components/ui/Badge";
import buttonStyles from "../../../components/ui/Button.module.css";
import Button from "../../../components/ui/Button";
import Loading from "../../../components/ui/Loading";
import Modal from "../../../components/ui/Modal";
import { TraineeRecord } from "../../../features/attendance/AttendancePage";
import { CertificateFileButtons } from "../../../features/certificates/CertificateFileActions";
import InterviewFeedbackModal from "../../../features/interviews/InterviewFeedbackModal";
import InterviewParticipants from "../../../features/interviews/InterviewParticipants";
import HrSurveyAnalytics from "../../../features/surveys/hr/HrSurveyAnalytics";
import { SurveyPreview } from "../../../features/surveys/hr/HrSurveySummary";
import { getSurvey } from "../../../features/surveys/hr/hrSurveyApi";
import { ApplicantAnswerList } from "../components/ApplicantAnswers";
import ApplicantDetailsModal from "../components/ApplicantDetailsModal";
import EvaluationDetailsModal from "../components/EvaluationDetailsModal";
import styles from "./HistoricalRecords.module.css";

export function RecordFields({ fields, className = "", wideLabels = [] }) {
  return <dl className={`${styles.fields} ${className}`}>
    {fields.map(([label, value]) => <div key={label} className={wideLabels.includes(label) ? styles.wideField : undefined}>
      <dt>{label}</dt>
      <dd><bdi>{value ?? "—"}</bdi></dd>
    </div>)}
  </dl>;
}

function SurveyRecord({ row, programId }) {
  const { t, i18n } = useTranslation("hrSurvey");
  const [attempt, setAttempt] = useState(0);
  const [data, setData] = useState(null);

  useEffect(() => {
    const controller = new AbortController();
    getSurvey(row.id, controller.signal, programId).then((survey) => {
      if (!controller.signal.aborted) setData({ survey });
    }).catch(() => {
      if (!controller.signal.aborted) setData({ failed: true });
    });
    return () => controller.abort();
  }, [row.id, programId, attempt]);

  if (!data) return <Loading />;
  if (data.failed) return <p role="alert">{t("requestFailed")} <Button variant="secondary" onClick={() => {
    setData(null);
    setAttempt(value => value + 1);
  }}>{t("reload")}</Button></p>;

  return <div className={styles.detail}>
    <SurveyPreview survey={data.survey} t={t} locale={i18n.language} />
    {data.survey.status !== "draft" &&
      <HrSurveyAnalytics id={row.id} status={data.survey.status} t={t} locale={i18n.language} programId={programId} />}
  </div>;
}

export function HistoryLink({ to, href, icon: Icon, children }) {
  const className = `${buttonStyles.btn} ${buttonStyles.secondary} ${buttonStyles.md} ${styles.actionLink}`;
  const content = <><Icon size={16} aria-hidden="true" /><span>{children}</span></>;
  return href ? <a href={href} target="_blank" rel="noreferrer" className={className}>{content}</a>
    : <Link to={to} className={className}>{content}</Link>;
}

export default function HistoricalRecordDetails({ tab, row, program, path, onClose, openRecord, formatDate, statusLabel }) {
  const { t } = useTranslation("hr");
  const label = (name) => t(`historicalRecords.${name}`);
  const common = (name) => t(`common:label.${name}`);
  const detail = row.details;
  const status = (kind, value) => <Badge tone={({
    accepted: "green", issued: "green", completed: "blue", excused: "green", unexcused: "red",
    rejected: "red", cancelled: "neutral", fired: "red", failed: "red", open: "green", scheduled: "amber",
  })[value] ?? "neutral"}>{statusLabel(kind, value)}</Badge>;
  if (tab === "applicants") {
    return <ApplicantDetailsModal readOnly applicant={detail.applicant} attachments={detail.attachments}
      attachmentPath={`${path}/applicants/${row.id}/attachments`} onClose={onClose} extraDetails={<>
        <RecordFields fields={[
          [t("englishScores:score"), row.english_test_score],
          [label("applicationId"), row.id],
          [label("commitment"), detail.applicant.commitment == null ? null : t(detail.applicant.commitment ? "evaluation:yes" : "evaluation:no")],
          [label("previousTraining"), detail.applicant.previous_training == null ? null : t(detail.applicant.previous_training ? "evaluation:yes" : "evaluation:no")],
        ]} />
        <ApplicantAnswerList result={detail} />
      </>} />;
  }
  if (tab === "evaluations") return <EvaluationDetailsModal evaluation={detail} onClose={onClose} />;
  if (tab === "interviews") {
    return <InterviewFeedbackModal savedRecord={row.evaluation != null || detail.feedback || detail.interview_note ? { ...detail, evaluation: row.evaluation } : {}}
      onClose={onClose}>
      {!detail.feedback && <InterviewParticipants details={detail.participants} />}
      <RecordFields fields={[
        [common("status"), status("interviews", row.status)],
        [label("date"), formatDate(row.date, true)],
        [t("interviews.location"), row.location],
        [label("duration"), detail.duration_minutes],
      ]} />
      {detail.map_url && <HistoryLink href={detail.map_url} icon={MapPin}>{label("map")}</HistoryLink>}
    </InterviewFeedbackModal>;
  }

  return <Modal title={row.name || row.trainee_name || row.trainee?.name || label(tab)} size={["attendance", "surveys"].includes(tab) ? "large" : "medium"} onClose={onClose}
      footer={<Button variant="secondary" onClick={onClose}>{t("common:action.close")}</Button>}>
    <div className={styles.detail}>
      {tab === "trainees" && <>
        <RecordFields wideLabels={[common("email")]} fields={[
          [label("traineeId"), row.id], [common("status"), status("trainees", row.status)],
          [common("phoneNumber"), detail.phone_number],
          [common("department"), detail.department], [label("supervisor"), detail.supervisor],
          [label("date"), formatDate(row.date)],
          [common("email"), detail.email],
        ]} />
        <div className={styles.links}>
          <Button variant="secondary" onClick={() => openRecord("applicants", detail.application_id)}>{label("applicantRecord")}</Button>
          <Button variant="secondary" onClick={() => openRecord("attendance", row.id)}>{t("attendance:recordTitle")}</Button>
        </div>
      </>}
      {tab === "absences" && <RecordFields wideLabels={[common("reason")]} fields={[
        [label("date"), formatDate(row.date)],
        [label("classification"), status(tab, row.classification)],
        [common("reason"), row.reason],
      ]} />}
      {tab === "leave" && <RecordFields wideLabels={[common("reason")]} fields={[
        [label("date"), formatDate(row.start_date)],
        [label("endDate"), formatDate(row.end_date)],
        [common("status"), status(tab, row.status)],
        [common("reason"), row.reason],
      ]} />}
      {tab === "attendance" && <TraineeRecord id={row.id} role="HR" back={onClose} programId={program.id} />}
      {tab === "announcements" && <>
        <RecordFields wideLabels={[label("description")]} fields={[
          [label("publisher"), row.publisher], [common("department"), row.department],
          [label("audience"), row.audience_count], [label("date"), formatDate(row.date, true)],
          [label("description"), detail.description],
        ]} />
        {row.survey_id && <Button variant="secondary" onClick={() => openRecord("surveys", row.survey_id)}>{t("workspace.results")}</Button>}
      </>}
      {tab === "surveys" && <SurveyRecord row={row} programId={program.id} />}
      {tab === "certificates" && <>
        <RecordFields fields={[
          [label("number"), row.number], [common("status"), status("certificates", row.status)],
          [label("date"), formatDate(row.date)], [label("batch"), detail.batch_id],
          [label("attempts"), detail.attempts], [label("failure"), detail.failure],
        ]} />
        <div className={styles.links}>
          {row.status === "issued" && <CertificateFileButtons certificate={{ ...row, program_name: program.name }} />}
          <HistoryLink icon={Archive} to={`/hr/certificates?tab=archive&archiveProgram=${program.id}&training_program_id=${program.id}`}>{t("certificates:archive.open")}</HistoryLink>
        </div>
      </>}
    </div>
  </Modal>;
}
