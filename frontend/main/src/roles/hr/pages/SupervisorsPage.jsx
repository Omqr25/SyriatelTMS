import { Plus, Users } from "lucide-react";
import { useId, useEffect, useMemo, useState } from "react";
import { useTranslation } from "react-i18next";
import Modal from "../../../components/ui/Modal";
import Table from "../../../components/ui/Table";
import TableActionButton from "../../../components/ui/TableActionButton";
import Pagination from "../../../components/ui/Pagination";
import useTrainees from "../../../hooks/HrHooks/useTrainees";
import Button from "../../../components/ui/Button";
import { Field, Input, Select } from "../../../components/ui/Field";
import form from "../../../components/ui/Form.module.css";
import GuardedFormModal from "../../../components/ui/GuardedFormModal";
import FloatingActionButton from "../../../components/ui/FloatingActionButton";
import HrPageActions from "../components/HrPageActions";
import Modal from "../../../components/ui/Modal";
import Table from "../../../components/ui/Table";
import Pagination from "../../../components/ui/Pagination";
import useHrReport from "../../../hooks/HrHooks/useHrReport";
import PaginatedTable from "../../../components/ui/PaginatedTable";

import styles from "./Pages.module.css";
import useSupervisors from "../../../hooks/HrHooks/useSupervisors";
import Loading from "../../../components/ui/Loading";
import useDepartments from "../../../hooks/HrHooks/useDepartments";
import { toast } from "react-toastify";

function AddSupervisorModal({ departments, loadingCreate, createSupervisors, onClose }) {
  const { t } = useTranslation("hr");
  const formId = useId();
  const initialDepartmentId = departments.length > 0 ? String(departments[0].id) : "";
  const [values, setValues] = useState({
    name: "",
    email: "",
    phone_number: "",
    department_id: "",
  });

  useEffect(() => {
    if (departments.length > 0 && values.department_id === "") {
      setValues((prev) => ({ ...prev, department_id: String(departments[0].id) }));
    }
  }, [departments, values.department_id]);

  const effectiveDepartmentId = values.department_id !== "" ? values.department_id : initialDepartmentId;

  const initialValues = useMemo(() => ({
    name: "",
    email: "",
    phone_number: "",
    department_id: initialDepartmentId,
  }), [initialDepartmentId]);

  const currentValues = useMemo(() => ({
    ...values,
    department_id: effectiveDepartmentId,
  }), [values, effectiveDepartmentId]);

  const updateField = (key, value) => {
    setValues((prev) => ({ ...prev, [key]: value }));
  };

  const handleSubmit = async (e, forceClose) => {
    e.preventDefault();
    const formData = new FormData(e.currentTarget);
    try {
      await createSupervisors(formData);
      toast.success(t("supervisors.created"));
      forceClose();
    } catch (error) {
      const message =
        error.response?.data?.message ||
        error.message ||
        " Create department error";
      toast.error(Array.isArray(message) ? message.join("، ") : message);
    }
  };

  return (
    <GuardedFormModal
      title={t("supervisors.add")}
      footer={({ requestClose }) => (
        <>
          <Button variant="secondary" disabled={loadingCreate} onClick={requestClose}>{t("common:action.cancel")}</Button>
          <Button type="submit" form={formId} loading={loadingCreate}>
            {t("action.save", { ns: "common" })}
          </Button>
        </>
      )}
      initialValues={initialValues}
      currentValues={currentValues}
      isSubmitting={loadingCreate}
      onClose={onClose}
      onDiscard={() => setValues({
        name: "",
        email: "",
        phone_number: "",
        department_id: initialDepartmentId,
      })}
    >
      {({ forceClose }) => (
        <form id={formId} className={form.form} onSubmit={(e) => handleSubmit(e, forceClose)}>
          <Field localizeValidation label={t("supervisors.name")}>
            <Input
              name="name"
              required
              value={values.name}
              onChange={(e) => updateField("name", e.target.value)}
            />
          </Field>
          <Field localizeValidation label={t("label.email", { ns: "common" })}>
            <Input
              type="email"
              name="email"
              required
              value={values.email}
              onChange={(e) => updateField("email", e.target.value)}
            />
          </Field>
          <Field localizeValidation label={t("label.phoneNumber", { ns: "common" })}>
            <Input
              type="phone"
              name="phone_number"
              required
              value={values.phone_number}
              onChange={(e) => updateField("phone_number", e.target.value)}
            />
          </Field>
          <Field localizeValidation label={t("label.department", { ns: "common" })}>
            <Select
              name="department_id"
              required
              value={effectiveDepartmentId}
              onChange={(e) => updateField("department_id", e.target.value)}
            >
              {departments.map((d) => (
                <option key={d.id} value={d.id}>
                  {d.name}-{d.location}
                </option>
              ))}
            </Select>
          </Field>
        </form>
      )}
    </GuardedFormModal>
  );
}

function SupervisorTraineesModal({ supervisor, onClose }) {
  const { t } = useTranslation("hr");
  const { trainees, loading, error, page, pagination, setPage, getTrainees } =
    useTrainees({ trainer_id: supervisor.id, status: "active" });

  const columns = [
    {
      key: "id",
      compact: true,
      header: t("trainees.traineeId"),
      render: (row) => <span className={styles.id}>#{row.id}</span>,
    },
    {
      key: "name",
      header: t("common:label.name"),
      render: (row) => <strong className={styles.strong}>{row.name}</strong>,
    },
    { key: "email", header: t("common:label.email") },
  ];

  return (
    <Modal title={t("supervisors.currentTrainees", { name: supervisor.name })} onClose={onClose}>
      {loading ? (
        <p role="status">{t("supervisors.loadingTrainees")}</p>
      ) : error ? (
        <>
          <p role="alert">{t("trainees.loadError")}</p>
          <Button variant="secondary" onClick={() => getTrainees().catch(() => {})}>
            {t("dashboard.retry")}
          </Button>
        </>
      ) : (
        <>
          <Table columns={columns} rows={trainees} emptyText={t("supervisors.noCurrentTrainees")} />
          <Pagination currentPage={page} totalPages={pagination.totalPages} onPageChange={setPage} />
        </>
      )}
    </Modal>
  );
}

export default function SupervisorsPage() {

  const { t } = useTranslation("hr");

  const [selectedSupervisor, setSelectedSupervisor] = useState(null);
  const [showAdd, setShowAdd] = useState(false);

  const { loading, supervisors, loadingCreate, createSupervisors ,refreshing} =
    useSupervisors();

  const { Departments } = useDepartments();

  const columns = [
    {
      key: "name",
      header: t("label.name", { ns: "common" }),
      render: (s) => <strong className={styles.strong}>{s.name}</strong>,
    },
    { key: "email", header: t("label.email", { ns: "common" }) },
    {
      key: "department",
      header: t("label.department", { ns: "common" }),
      render: (s) => <span className={styles.accent}>{s.department.name}</span>,
    },
    {
      key: "actions",
      align: "center",
      compact: true,
      header: t("common:label.actions"),
      render: (s) => (
        <TableActionButton icon={Users} label={t("supervisors.currentTrainees", { name: s.name })}
          onClick={() => setSelectedSupervisor(s)} />
      ),
    },
  ];

  return loading ? (
    <Loading />
  ) : (
    <>
      <FloatingActionButton icon={Plus} onClick={() => setShowAdd(true)}>
        {t("supervisors.add")}
      </FloatingActionButton>
      <HrPageActions update={refreshing} />
      <PaginatedTable columns={columns} rows={supervisors} />

      {selectedSupervisor && (
        <SupervisorTraineesModal
          key={selectedSupervisor.id}
          supervisor={selectedSupervisor}
          onClose={() => setSelectedSupervisor(null)}
        />
      )}

      {showAdd && (
        <AddSupervisorModal
          departments={Departments}
          loadingCreate={loadingCreate}
          createSupervisors={createSupervisors}
          onClose={() => setShowAdd(false)}
        />
      )}
    </>
  );
}
