import { useTranslation } from "react-i18next";
import Button from "../../../components/ui/Button";
import { Field, Input, Select } from "../../../components/ui/Field";
import GuardedFormModal from "../../../components/ui/GuardedFormModal";
import form from "../../../components/ui/Form.module.css";

import { useId, useState } from "react";
import { createInterviewApi } from "../../../Api/HrApi/interviewApi";
import { toast } from "react-toastify";

export default function ScheduleInterviewModal({ applicant, onClose, update }) {
  const { t, i18n } = useTranslation("hr");
  const supervisors = Array.isArray(applicant.supervisors)
    ? applicant.supervisors
    : applicant.supervisors
      ? [applicant.supervisors]
      : [];
  const [initialValues] = useState(() => ({
    trainer_id: supervisors.length === 1 ? String(supervisors[0].id) : "",
    date: "",
    time: "",
    location: t("applicants.defaultLocation"),
  }));
  const [values, setValues] = useState(initialValues);
  const [loading, setLoading] = useState(false);
  const dateErrorId = useId();
  const weekday = new Date(`${values.date}T00:00:00Z`).getUTCDay();
  const nonWorkingDay = weekday === 5 || weekday === 6;

  const updateField = (key, value) => {
    setValues((prev) => ({ ...prev, [key]: value }));
  };

  const handleSubmit = async (e, forceClose) => {
    e.preventDefault();
    if (loading || nonWorkingDay) return;
    setLoading(true);
    try {
      const body = {
        trainer_id: values.trainer_id,
        time: `${values.date} ${values.time}`,
        location: values.location,
      };

      const data = await createInterviewApi(applicant.id, body, i18n.language);
      toast.success(data.message || "success");
      if (update) {
        await update(true);
      }
      forceClose();
    } catch (error) {
      const message =
        error.response?.data?.message || error.message || "error in interview";

      toast.error(Array.isArray(message) ? message.join("، ") : message);
    } finally {
      setLoading(false);
    }
  };

  return (
    <GuardedFormModal
      title={t("applicants.interviewTitle", {
        name: applicant.full_name || applicant.name,
      })}
      initialValues={initialValues}
      currentValues={values}
      isSubmitting={loading}
      onClose={onClose}
      onDiscard={() => setValues(initialValues)}
    >
      {({ forceClose }) => (
        <form className={form.form} onSubmit={(e) => handleSubmit(e, forceClose)}>
          <Field label={t("applicants.supervisorName")}>
            <Select
              name="trainer_id"
              required
              value={values.trainer_id}
              onChange={(event) => updateField("trainer_id", event.target.value)}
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
              <Input
                type="date"
                name="date"
                value={values.date}
                required
                aria-invalid={nonWorkingDay}
                aria-describedby={nonWorkingDay ? dateErrorId : undefined}
                onChange={(event) => updateField("date", event.target.value)}
              />
            </Field>
            <Field label={t("applicants.interviewTime")}>
              <Input
                type="time"
                name="time"
                value={values.time}
                required
                onChange={(event) => updateField("time", event.target.value)}
              />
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
              value={values.location}
              onChange={(event) => updateField("location", event.target.value)}
            />
          </Field>
          <Button type="submit" loading={loading} disabled={nonWorkingDay}>
            {t("action.save", { ns: "common" })}
          </Button>
        </form>
      )}
    </GuardedFormModal>
  );
}
