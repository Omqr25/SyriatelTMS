import { useEffect, useRef, useState } from 'react';
import { Camera, UserRound } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useAuth } from '../../context/AuthContext';
import Button from '../../components/ui/Button';
import { getProfilePhoto, removeProfilePhoto, uploadProfilePhoto } from './accountApi';
import styles from './AccountProfile.module.css';

const photoTypes = ['image/jpeg', 'image/png', 'image/webp'];
const maxPhotoSize = 5 * 1024 * 1024;

export default function ProfilePhotoEditor({ initials, children }) {
  const { t } = useTranslation('account');
  const { token } = useAuth();
  const input = useRef(null);
  const [photo, setPhoto] = useState(null);
  const [selected, setSelected] = useState(null);
  const [previewUrl, setPreviewUrl] = useState(null);
  const [loading, setLoading] = useState(true);
  const [pending, setPending] = useState(null);
  const [feedback, setFeedback] = useState(null);
  const image = selected ?? photo;

  useEffect(() => {
    const request = new AbortController();
    getProfilePhoto(token, request.signal)
      .then((stored) => {
        if (!request.signal.aborted) setPhoto(stored);
      })
      .catch(() => {
        if (!request.signal.aborted) setFeedback({ key: 'loadFailed', error: true });
      })
      .finally(() => {
        if (!request.signal.aborted) setLoading(false);
      });

    return () => request.abort();
  }, [token]);

  useEffect(() => {
    if (!image) {
      setPreviewUrl(null);
      return;
    }
    const url = URL.createObjectURL(image);
    setPreviewUrl(url);
    return () => URL.revokeObjectURL(url);
  }, [image]);

  function selectPhoto(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    if (file.size > maxPhotoSize || (file.type && !photoTypes.includes(file.type))) {
      setFeedback({ key: 'invalid', error: true });
      return;
    }
    setSelected(file);
    setFeedback(null);
  }

  async function updatePhoto(action) {
    setPending(action);
    setFeedback(null);
    try {
      if (action === 'save') setPhoto(await uploadProfilePhoto(selected, token));
      else {
        await removeProfilePhoto(token);
        setPhoto(null);
      }
      setSelected(null);
      setFeedback({ key: action === 'save' ? 'saved' : 'removed' });
    } catch (error) {
      const status = error.response?.status;
      setFeedback({
        key: status === 413 || status === 422 ? 'invalid' : 'saveFailed',
        error: true,
      });
    } finally {
      setPending(null);
    }
  }

  return (
    <header className={styles.hero}>
      <div className={styles.person}>
        <div className={styles.avatar}>
          {previewUrl ? (
            <img src={previewUrl} alt={t('photo.alt')} />
          ) : (
            <span aria-hidden="true">{initials || <UserRound size={27} />}</span>
          )}
        </div>
        {children}
      </div>

      <div className={styles.photoControls}>
        <input ref={input} type="file" accept={photoTypes.join(',')} hidden onChange={selectPhoto} />
        <div className={styles.photoActions}>
          {selected ? (
            <>
              <Button size="sm" loading={pending === 'save'} onClick={() => updatePhoto('save')}>{t('photo.save')}</Button>
              <Button size="sm" variant="secondary" disabled={!!pending} onClick={() => {
                setSelected(null);
                setFeedback(null);
              }}>{t('photo.cancel')}</Button>
            </>
          ) : (
            <>
              <Button size="sm" variant="secondary" icon={Camera} disabled={loading || !!pending} onClick={() => input.current?.click()}>
                {t(photo ? 'photo.change' : 'photo.add')}
              </Button>
              {photo && (
                <Button size="sm" variant="secondary" loading={pending === 'remove'} onClick={() => updatePhoto('remove')}>
                  {t('photo.remove')}
                </Button>
              )}
            </>
          )}
        </div>
        <p className={styles.photoHint}>{t('photo.hint')}</p>
        {feedback && (
          <p className={feedback.error ? styles.photoError : styles.photoSuccess} role={feedback.error ? 'alert' : 'status'}>
            {t(`photo.${feedback.key}`)}
          </p>
        )}
      </div>
    </header>
  );
}
