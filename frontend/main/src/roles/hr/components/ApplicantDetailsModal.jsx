import ApplicantRecommendations from "./matching/ApplicantRecommendations";
import ApplicationAttachmentButton from "../../../components/ui/ApplicationAttachmentButton";
import { useTranslation } from "react-i18next";
import Button from "../../../components/ui/Button";
import Modal from "../../../components/ui/Modal";
import styles from "./ApplicantDetailsModal.module.css";
import { Link } from "react-router-dom";
import StatusBadge from "./StatusBadge";
export default function ApplicantDetailsModal({
  applicant,
  extraDetails,
  onClose,
  onAssign,
  onSchedule,
  readOnly = false,
  attachments,
  attachmentPath,
}) {
  const { t } = useTranslation("hr");
  const c = (key) => t(key, { ns: "common" });
  return (
    <Modal
      size="large"
      title={t("applicants.detailsTitle", { name: applicant.full_name })}
      onClose={onClose}
    > 
      
      <dl className={styles.grid}>

          <div>
          <dt>{c("label.status")}</dt>
          <dd> <StatusBadge status={applicant.status } /> </dd>
        </div>

        <div>
          <dt>{c("label.gpa")}</dt>
          <dd>{applicant.gpa == null ? "—" : `${applicant.gpa}%`}</dd>
        </div>
        <div>
          <dt>{t("profile.yearOfStudy", { ns: "trainee" })}</dt>
          <dd>{applicant.year_of_study}</dd>
        </div>
        <div>
          <dt>{c("label.university")}</dt>
          <dd>{applicant.university|| "empty "}</dd>
        </div>

        <div>
          <dt>{c("label.major")}</dt>
          <dd>{applicant.academic_major || "empty" }</dd>
        </div>

        <div>
          <dt>{c("label.fieldOfStudy")}</dt>
          <dd>{applicant.field_of_study ||"empty " }</dd>
        </div>
        <div>
          <dt>{c("label.city")}</dt>
          <dd>{applicant.city}</dd>
        </div>

        <div>
          <dt>{c("label.address")}</dt>
          <dd>{applicant.home_address|| " empty"}</dd>
        </div>

        <div>
          <dt>{c("label.phoneNumber")}</dt>
          <dd><bdi>{applicant.phone_number}</bdi></dd>
        </div>

         <div>
          <dt>{c("label.email")}</dt>
          <dd><bdi>{applicant.email}</bdi></dd>
        </div>

        <div>
          <dt>{t("profile.birthDate", { ns: "trainee" })}</dt>
          <dd><bdi dir="ltr">{applicant.birth_date ?? "—"}</bdi></dd>
        </div>

         <div>
          <dt>{c("label.age")}</dt>
          <dd>{applicant.birth_date ? new Date().getFullYear() - new Date(applicant.birth_date).getFullYear() : "—"}</dd>
        </div>

         <div>
          <dt>{c("label.technicalSkills")}</dt>
          <dd>{applicant.technical_skills ||"empty "}</dd>
        </div>

         <div>
          <dt>{c("label.SubmissionDate")}</dt>
          <dd>{applicant.submission_date?.slice(0, 10) ?? "—"}</dd>
        </div>

        <div>
          <dt>{t("applicants.howHeard")}</dt>
          <dd>
            {applicant.how_heard
              ? t(`applicants.howHeardOptions.${applicant.how_heard}`, {
                  defaultValue: applicant.how_heard,
                })
              : t("applicants.notSpecified")}
          </dd>
        </div>

        <div>
          <dt>{c("label.additionalInfo")}</dt>
          <dd>{applicant.additional_info || t("applicants.notSpecified")}</dd>
        </div>
      </dl>

      {extraDetails}
      {!readOnly && applicant.id && applicant.training_program_id && (
        <ApplicantRecommendations key={`${applicant.training_program_id}:${applicant.id}`} applicant={applicant} />
      )}

      <h5 className={styles.sub}>{t("applicants.attachments")}</h5>
      <div className={styles.files}>
        {[
          ["cv", "label.cv"],
          ["academic_qualification", "label.academicQualification"],
          ["national_id", "label.nationalID"],
          ["personal_photo", "label.personalPhoto"],
        ].filter(([type]) => !attachments || attachments.includes(type)).map(([type, label]) => (
          <ApplicationAttachmentButton key={type} applicationId={applicant.id} attachmentType={type} path={attachmentPath && `${attachmentPath}/${type}`}>
            {c(label)}
          </ApplicationAttachmentButton>
        ))}
      </div>

      {readOnly && attachments?.length === 0 && <p>—</p>}
      {!readOnly && applicant.status === "active" && <p>{t("applicants.activeTraineeHelp")} <Link to="/hr/trainees">{t("nav.trainees")}</Link></p>}
      {!readOnly && !applicant.reuse?.recognized_interview && applicant.status === "accepted" && <p>{t("applicants.acceptedHelp")} <Link to="/hr/interviews">{t("nav.interviews")}</Link></p>}
      {!readOnly && <div className={styles.actions}>
        {applicant.status=="pending" && <Button onClick={onAssign}>{t("applicants.assignToDept")}</Button>}

      {applicant.status === "qualified" && (
  <Button variant="dark" onClick={onSchedule}>
    {t("applicants.scheduleInterview")}
  </Button>
)}
      </div>}
    </Modal>
  );
}
