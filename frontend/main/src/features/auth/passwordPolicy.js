import { useEffect, useState } from 'react';
import api from '../../Api/axios';

const defaultMinimum = 12;

export function usePasswordMinimum(enabled = true) {
  const [minimum, setMinimum] = useState(defaultMinimum);
  useEffect(() => {
    if (!enabled) return;
    const controller = new AbortController();
    api.get('auth/password-policy', { signal: controller.signal })
      .then(({ data }) => {
        if (Number.isInteger(data?.minimum) && data.minimum > 0) setMinimum(data.minimum);
      })
      .catch(() => {}); // Offline fallback. The server validates every submission.
    return () => controller.abort();
  }, [enabled]);
  return minimum;
}

export function meetsPasswordPolicy(value, minimum = defaultMinimum) {
  return [...value].length >= minimum && /\p{Ll}/u.test(value) && /\p{Lu}/u.test(value)
    && /\p{N}/u.test(value) && /[\p{Z}\p{S}\p{P}]/u.test(value)
    && new TextEncoder().encode(value).length <= 72;
}
