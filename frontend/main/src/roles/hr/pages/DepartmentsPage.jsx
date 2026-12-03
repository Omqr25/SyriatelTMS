import { Building2, MapPin, Plus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import Button from '../../../components/ui/Button';
import Card from '../../../components/ui/Card';
import { Field, Input } from '../../../components/ui/Field';
import form from '../../../components/ui/Form.module.css';
import GuardedFormModal from '../../../components/ui/GuardedFormModal';
import FloatingActionButton from '../../../components/ui/FloatingActionButton';
import HrPageActions from '../components/HrPageActions';


import styles from './DepartmentsPage.module.css';
import useDepartments from '../../../hooks/HrHooks/useDepartments';
import Loading from "../../../components/ui/Loading";
import { toast } from 'react-toastify';

const INITIAL_VALUES = { name: '', location: '' };

export default function DepartmentsPage() {
  const { t } = useTranslation('hr');

  const [showAdd, setShowAdd] = useState(false);
  const [values, setValues] = useState(INITIAL_VALUES);

  const {Departments ,loading ,loadingCreate,createDepartments,refreshing}=useDepartments()

  const closeAndReset = () => {
    setValues(INITIAL_VALUES);
    setShowAdd(false);
  };

  const handleSubmit = async (e, forceClose) => {
    e.preventDefault();
    const formData = new FormData(e.currentTarget);
    try {
        const data = await createDepartments(formData);
        console.log("data",data)
        toast.success(data.message)
        setValues(INITIAL_VALUES);
        forceClose();

    } catch (error) {
      const message =
      error.response?.data?.message ||
      error.message ||
      " Create department error";

    toast.error(
      Array.isArray(message)
        ? message.join("، ")
        : message
    );
    }
    // run('add', async () => {
    //   await addDepartment({ name: data.get('name'), location: data.get('location') });
    //   toast(t('departments.toast.added'));
    //   setShowAdd(false);
    // });
  };

  return loading ?(<Loading/>): (
    <>
      <FloatingActionButton icon={Plus} onClick={() => { setValues(INITIAL_VALUES); setShowAdd(true); }}>
        {t('departments.add')}
      </FloatingActionButton>
      <HrPageActions update={refreshing} />

      <div className={styles.grid}>
        {Departments.map((d) => (
          <Card key={d.id} className={styles.card}>
            <span className={styles.icon}><Building2 size={22} /></span>
            <h4>{d.name}</h4>
            <p className={styles.location}><MapPin size={14} /> {d.location}</p>
            <div className={styles.footer}>
              <span>{t('departments.supervisorsCount')}</span>
              <strong>{d.trainers_count}</strong>
            </div>
          </Card>
        ))}
      </div>

      {showAdd && (
        <GuardedFormModal
          title={t('departments.add')}
          initialValues={INITIAL_VALUES}
          currentValues={values}
          isSubmitting={loadingCreate}
          onClose={closeAndReset}
          onDiscard={() => setValues(INITIAL_VALUES)}
        >
          {({ forceClose }) => (
            <form className={form.form} onSubmit={(e) => handleSubmit(e, forceClose)}>
              <Field label={t('departments.name')}>
                <Input
                  name="name"
                  required
                  value={values.name}
                  onChange={(e) => setValues((prev) => ({ ...prev, name: e.target.value }))}
                />
              </Field>
              <Field label={t('departments.location')}>
                <Input
                  name="location"
                  required
                  value={values.location}
                  onChange={(e) => setValues((prev) => ({ ...prev, location: e.target.value }))}
                />
              </Field>
              <Button type="submit" loading={loadingCreate}>{t('action.save', { ns: 'common' })}</Button>
            </form>
          )}
        </GuardedFormModal>
      )}
    </>
  );
}
