import { useTranslation } from "react-i18next";
import Button from "../../../components/ui/Button";
import { Field, Input, Select } from "../../../components/ui/Field";
import Modal from "../../../components/ui/Modal";
import form from "../../../components/ui/Form.module.css";

import { useId, useState } from "react";
import { createInterviewApi } from "../../../Api/HrApi/interviewApi";
import { toast } from "react-toastify";
export default function ScheduleInterviewModal({ applicant, onClose, update }) {
  const { t, i18n } = useTranslation("hr");
  const [loading, setLoading] = useState(false);
  const [date, setDate] = useState("");
  const dateErrorId = useId();
  const weekday = new Date(`${date}T00:00:00Z`).getUTCDay();
  const nonWorkingDay = weekday === 5 || weekday === 6;
  const supervisors = Array.isArray(applicant.supervisors)
    ? applicant.supervisors
    : applicant.supervisors
      ? [applicant.supervisors]
      : [];

  const handleSubmit = async (e) => {
    e.preventDefault();
    if (loading || nonWorkingDay) return;
    setLoading(true);
    try {
      const formData = new FormData(e.currentTarget);
      const body = {
        trainer_id: formData.get("trainer_id"),
        time: formData.get("date") + " " + formData.get("time"),
        location: formData.get("location"),
      };

      const data = await createInterviewApi(applicant.id, body, i18n.language);
      toast.success(data.message || "success");
      if (update) {
        await update(true);
      }
      onClose();
    } catch (error) {
      const message =
        error.response?.data?.message || error.message || "error in interview";

      toast.error(Array.isArray(message) ? message.join("، ") : message);
    } finally {
      setLoading(false);
    }
  };

  return (
    <Modal
      title={t("applicants.interviewTitle", {
        name: applicant.full_name || applicant.name,
      })}
      onClose={() => !loading && onClose()}
    >
      <form className={form.form} onSubmit={handleSubmit}>
        <Field label={t("applicants.supervisorName")}>
          <Select
            name="trainer_id"
            required
            defaultValue={supervisors.length === 1 ? supervisors[0].id : ""}
          >
            <option value="">{t("applicants.chooseSupervisor")}</option>
            {supervisors.map((supervisor) => (
              <option key={supervisor.id} value={supervisor.id}>
                {supervisor.name}
              </option>
            ))}
          </Select>
        </Field>
        <div className={form.row}>
          <Field label={t("applicants.interviewDate")}>
            <Input type="date" name="date" value={date} required
              aria-invalid={nonWorkingDay} aria-describedby={nonWorkingDay ? dateErrorId : undefined}
              onChange={(event) => setDate(event.target.value)} />
          </Field>
          <Field label={t("applicants.interviewTime")}>
            <Input type="time" name="time" required />
          </Field>
        </div>
        {nonWorkingDay && <p className={form.error} id={dateErrorId} role="alert">
          {t("applicants.interviewNonWorkingDay")}
        </p>}
        <Field label={t("applicants.interviewLocation")}>
          <Input
            type="text"
            name="location"
            required
            defaultValue={t("applicants.defaultLocation")}
          />
        </Field>
        <Button type="submit" loading={loading} disabled={nonWorkingDay}>
          {t("action.save", { ns: "common" })}
        </Button>
      </form>
    </Modal>
  );
}
