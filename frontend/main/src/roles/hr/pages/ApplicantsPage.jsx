import EnrollmentDialog from "../components/EnrollmentDialog";
import TableActionButton from "../../../components/ui/TableActionButton";
import { useEffect, useRef, useState } from "react";
import { History, UserPlus, TriangleAlert, Eye, X, ChevronDown, ChevronUp, ChevronsUpDown } from "lucide-react";
import { ENGLISH_SCORES_CHANGED } from "../../../Api/HrApi/englishScoreImportsApi";
import { useNavigate, useSearchParams } from "react-router-dom";
import { useTranslation } from "react-i18next";
import Button from "../../../components/ui/Button";
import layout from "../../../components/layout/PageLayout.module.css";
import SearchFilterBar from "../../../components/ui/SearchFilterBar";
import { Field, Select } from "../../../components/ui/Field";
import Table from "../../../components/ui/Table";
import {
  ACADEMIC_YEAR_KEYS,
  CITY_KEYS,
  MAJOR_KEYS,
  APPLICANT_STATUS_Arr,
} from "../../../constants";
import AdmissionFilters, { admissionFilterGroups } from "../components/AdmissionFilters";
import ApplicantAnswers from "../components/ApplicantAnswers";
import ApplicantDetailsModal from "../components/ApplicantDetailsModal";
import ApplicantScore from "../components/ApplicantScore";
import AssignDepartmentModal from "../components/AssignDepartmentModal";
import StatusBadge from "../components/StatusBadge";
import styles from "./ApplicantsPage.module.css";
import useApplicants from "../../../hooks/HrHooks/useApplicants";
import Modal from "../../../components/ui/Modal";
import { toast } from "react-toastify";
import Pagination from "../../../components/ui/Pagination";

const ADMISSION_MINIMUMS = { gpa: 70, english: 45 };

export default function ApplicantsPage() {
  const { t } = useTranslation("hr");
  const navigate = useNavigate();
  const c = (key, opts) => t(key, { ns: "common", ...opts });

  const {
    applicants,
    previous,
    changeView,
    destination,
    reuse,
    admit,
    loading,
    loadApplicants,
    // Applicant
    loadApplicant,
    applicant,
    // Loading
    actionLoading,
    applicantLoading,
    clearApplicant,
    assign,
    rejectLOading,
    // Normal pagination
    page,
    pagination,
    setPage,
    // Search
    filters,
    updateFilter,
    sort,
    toggleSort,
    resetFilters,
    // reject
    reject,
  } = useApplicants();

  useEffect(() => {
    const refreshScores = (event) => {
      if (event.key === ENGLISH_SCORES_CHANGED) loadApplicants();
    };
    window.addEventListener("storage", refreshScores);
    return () => window.removeEventListener("storage", refreshScores);
  }, [loadApplicants]);

  const handleViewDetails = async (id) => {
    const data = await loadApplicant(id);

    if (!data) {
      return;
    }
    setModal({
      type: "details",
    });
  };

  const [modal, setModal] = useState(null);
  const [params, setParams] = useSearchParams();
  const requested = params.get("record");
  const opened = useRef(null);
  useEffect(() => {
    if (!/^[1-9]\d*$/.test(requested ?? "")) {
      opened.current = null;
      return;
    }
    if (opened.current === requested) return;
    opened.current = requested;
    loadApplicant(Number(requested)).then((result) => {
      if (result && opened.current === requested) setModal({ type: "details" });
    });
  }, [requested, loadApplicant]);

  const openModal = (type) => {
    setModal({ type });
  };

  const closeModal = () => {
    setModal(null);
    clearApplicant();
    if (params.has("record")) {
      const next = new URLSearchParams(params);
      next.delete("record");
      setParams(next, { replace: true });
    }
  };
  const sortableHeader = (key, label) => {
    const direction = sort?.key === key ? sort.direction : null;
    const Icon = direction === "asc" ? ChevronUp : direction === "desc" ? ChevronDown : ChevronsUpDown;

    return {
      ariaSort: direction === "asc" ? "ascending" : direction === "desc" ? "descending" : undefined,
      header: (
        <button type="button" className={styles.sortHeader} onClick={() => toggleSort(key)}>
          {label}
          <Icon size={14} className={direction ? styles.activeSort : undefined} aria-hidden="true" />
        </button>
      ),
    };
  };

  const recognized = applicant?.reuse?.recognized_interview;
  const columns = [
    {
      key: "name",
      ...sortableHeader("name", c("label.name")),
      render: (a) => (
        <>
          <button type="button" className={styles.nameBtn} onClick={() => handleViewDetails(a.id)}
            disabled={!!applicantLoading || actionLoading}>
            {a.full_name}
          </button>
          {previous && <div className={styles.program} dir="auto">{a.source_program}</div>}
          {a.missing_questions_count > 0 && (
            <div className={styles.warning}>
              <TriangleAlert size={15} aria-hidden="true" />
              {t("reuse.missing", { count: a.missing_questions_count })}
            </div>
          )}
        </>
      ),
    },
    { key: "email", header: c("label.email") },
    {
      key: "gpa",
      compact: true,
      ...sortableHeader("gpa", c("label.gpa")),
      render: (a) => (
        <ApplicantScore
          value={a.gpa}
          formattedValue={`${a.gpa}%`}
          minimum={ADMISSION_MINIMUMS.gpa}
          warning={t("applicants.admission.lowGpa", { minimum: ADMISSION_MINIMUMS.gpa })}
          iconLabel={t("applicants.admission.scoreDetails", { score: c("label.gpa") })}
        />
      ),
    },
    {
      key: "english_test_score",
      compact: true,
      ...sortableHeader("english_test_score", t("englishScores:score")),
      render: (a) => (
        <ApplicantScore
          value={a.english_test_score}
          formattedValue={a.english_test_score}
          minimum={ADMISSION_MINIMUMS.english}
          warning={t("applicants.admission.lowEnglish", { minimum: ADMISSION_MINIMUMS.english })}
          pending={t("applicants.admission.missingEnglish")}
          iconLabel={t("applicants.admission.scoreDetails", { score: t("englishScores:score") })}
        />
      ),
    },
    {
      key: "status",
      compact: true,
      ...sortableHeader("status", c("label.status")),
      render: (a) => <StatusBadge status={a.status} />,
    },
    {
      key: "actions",
      align: "center",
      compact: true,
      header: c("label.actions"),
      render: (a) => (
        <div className={styles.actions}>
          <TableActionButton
            icon={Eye}
            label={c("action.viewDetails")}
            onClick={() => handleViewDetails(a.id)}
            loading={applicantLoading === a.id}
            disabled={!!applicantLoading || actionLoading}
          />
          {previous ? (
            <TableActionButton icon={UserPlus} variant="success" label={t("reuse.create")}
              disabled={!destination || actionLoading || !!applicantLoading || loading}
              onClick={() => setModal({ type: "reuse", applicant: a, destination })} />
          ) : [
            "pending",
            "assigned",
            "qualified",
            "for interview",
            "interviewed",
          ].includes(a.status) && (
            <TableActionButton
              icon={X}
              variant="danger"
              label={t("applicants.reject")}
              loading={rejectLOading == a.id}
              disabled={actionLoading || !!applicantLoading}
              onClick={() => setModal({ type: "reject", applicant: a })}
            />
          )}
        </div>
      ),
    },
  ];

  const selects = [
    { key: "status", title: c("label.status"), values: APPLICANT_STATUS_Arr, prefix: "status.applicant" },
    { key: "year", title: c("label.academicYear"), values: ACADEMIC_YEAR_KEYS, prefix: "academicYear" },
    { key: "major", title: c("label.fieldOfStudy"), values: MAJOR_KEYS, prefix: "major" },
    { key: "city", title: c("label.city"), values: CITY_KEYS, prefix: "city" },
  ].map(({ key, title, values, prefix }) => ({
    key, title, options: values.map((value) => [value, c(`${prefix}.${value}`)]),
  }));
  const admissionGroups = admissionFilterGroups(t, ADMISSION_MINIMUMS);
  const activeFilters = [...selects, ...admissionGroups].flatMap(({ key, title, options }) => {
    const value = filters[key];
    const option = value && options.find(([id]) => id === value);
    return option ? [{ key, label: `${title} · ${option[1]}`, onRemove: () => updateFilter(key, "") }] : [];
  });

  return (
    <>
      <div className={layout.stack}>
        <SearchFilterBar rowEnd={
          <Button icon={History} variant={previous ? "soft" : "secondary"}
            aria-pressed={!!previous} disabled={actionLoading}
            onClick={() => changeView(!previous)}>
            {t("reuse.previous")}
          </Button>
        } search={{
          label: c("label.search"),
          value: filters.search ?? "",
          onChange: (value) => updateFilter("search", value),
        }} activeFilters={activeFilters} onReset={resetFilters}>
          <div className={styles.filterGrid}>
            {selects.map(({ key, title, options }) => (
              <Field label={title} key={key}>
                <Select value={filters[key] ?? ""} onChange={(event) => updateFilter(key, event.target.value)}>
                  <option value="">{c(key === "status" ? "searchFilter.allStatuses" : "label.all")}</option>
                  {options.map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                </Select>
              </Field>
            ))}
          </div>
          <div className={styles.admissionFilters}>
            <h3>{t("applicants.admission.label")}</h3>
            <div className={styles.filterGrid}>
              <AdmissionFilters groups={admissionGroups} filters={filters} updateFilter={updateFilter} />
            </div>
          </div>
        </SearchFilterBar>

        {previous && destination && (
          <div className={styles.destination}>{t("reuse.destination")} <bdi>{destination.name}</bdi></div>
        )}
        <div aria-busy={loading} style={{ opacity: loading ? 0.5 : 1 }}>
          <Table
            columns={columns}
            rows={applicants}
            emptyText={t(previous && !loading && !destination ? "reuse.closed" : "applicants.empty")}
          />
        </div>

        <Pagination
          currentPage={page}
          totalPages={pagination.totalPages}
          onPageChange={setPage}
        />
      </div>

      {modal?.type === "reuse" && (
        <Modal size="small" title={t("reuse.create")} onClose={() => !actionLoading && closeModal()}
          footer={<>
            <Button variant="secondary" disabled={actionLoading} onClick={closeModal}>{c("action.cancel")}</Button>
            <Button loading={actionLoading} onClick={async () => {
              const result = await reuse(modal.applicant.id, modal.destination.id);
              if (!result) return;
              closeModal();
              changeView(false, true);
              toast.success(t("reuse.created"));
            }}>{t("reuse.create")}</Button>
          </>}>
          <p>{t("reuse.prompt", { name: modal.applicant.full_name, program: modal.destination.name })}</p>
          <p>{t(modal.applicant.status === "interviewed" ? "reuse.carryInterview" : "reuse.screen")}</p>
        </Modal>
      )}
      {modal?.type === "reject" && (
        <Modal
          size="small"
          title={t("applicants.reject")}
          onClose={() => !actionLoading && closeModal()}
          footer={
            <>
              <Button variant="secondary" disabled={actionLoading} onClick={closeModal}>{c("action.cancel")}</Button>
              <Button
                variant="danger"
                loading={actionLoading}
                onClick={async () => {
                  const result = await reject(modal.applicant.id);
                  if (result) {
                    toast.success(t("applicants.toast.rejected"));
                    closeModal();
                  }
                }}
              >
                {t("applicants.reject")}
              </Button>
            </>
          }
        >
          <p>
            {t("applicants.confirmReject", { name: modal.applicant.full_name })}
          </p>
        </Modal>
      )}
      {modal?.type === "details" && applicant && (
        <ApplicantDetailsModal
          applicant={applicant}
          readOnly={previous}
          extraDetails={<>
            {recognized && (
              <section className={styles.recognized}>
                <h5>{t("reuse.recognized")}</h5>
                <p>{t("reuse.interview", { source: applicant.reuse.source_application_id,
                  date: recognized.date, score: recognized.evaluation })}</p>
                {applicant.reuse.training_supervisor && <p>{t("applicants.chooseSupervisor")} · {applicant.reuse.training_supervisor}</p>}
                {!previous && applicant.status === "interviewed" && (
                  <Button onClick={() => openModal("admit")}>{t("reuse.admit")}</Button>
                )}
                {!previous && applicant.status === "accepted" && (
                  <Button onClick={() => openModal("placement")}>{t("interviews.activateAccount")}</Button>
                )}
              </section>
            )}
            {!previous && applicant.status === "active" && (
              <Button variant="secondary" onClick={() => openModal("placement")}>{t("enrollment.manage")}</Button>
            )}
            <ApplicantAnswers key={applicant.id} applicationId={applicant.id}
              onSaved={!previous && applicant.reuse ? loadApplicants : undefined} />
          </>}
          onClose={() => !actionLoading && closeModal()}
          onAssign={() => openModal("assign")}
          onSchedule={() => {
            if (applicant.status !== "qualified") return;
            navigate(`/hr/assigned-requests?${new URLSearchParams({ schedule: applicant.id })}`);
          }}
        />
      )}
      {modal?.type === "placement" && applicant && (
        <EnrollmentDialog applicant={applicant} onClose={() => openModal("details")}
          onSaved={() => { closeModal(); loadApplicants(); }} />
      )}
      {["admit", "assign"].includes(modal?.type) && applicant && (
        <AssignDepartmentModal
          applicant={applicant}
          onClose={closeModal}
          admission={modal.type === "admit"}
          assign={modal.type === "admit" ? admit : assign}
          actionLoading={actionLoading}
        />
      )}
    </>
  );
}
