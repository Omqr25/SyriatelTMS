

import {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useState,
} from "react";

import { toast } from "react-toastify";
import i18next from "i18next";
import api, { ACCESS_TOKEN_KEY as STORAGE_KEY } from "../Api/axios";
import { revokeBrowserRegistration } from "../firebase/registration";
import { decodeJwt, isTokenExpired, TRAINING_PROGRAM_ENDED } from "../features/auth/auth.utils";

const AuthContext = createContext(null);

function belongsToRevokedSession(token, userId, sessionVersion) {
  const claims = token && decodeJwt(token);
  return claims && String(claims.sub) === String(userId) && (claims.session_version ?? 0) < sessionVersion;
}


/*
 * قراءة JWT من localStorage عند تشغيل التطبيق
 */
function getStoredToken() {
  const token = localStorage.getItem(STORAGE_KEY);

  if (!token) {
    return null;
  }

  // إذا انتهت صلاحية JWT نحذفه
  if (isTokenExpired(token)) {
    void revokeBrowserRegistration(token);
    localStorage.removeItem(STORAGE_KEY);
    sessionStorage.removeItem(STORAGE_KEY);
    return null;
  }

  return token;
}

async function revokeSession(token) {
  let deadline;
  try {
    await Promise.race([
      revokeBrowserRegistration(token, { serverRevoked: decodeJwt(token)?.survey_only === true }),
      new Promise((resolve) => { deadline = window.setTimeout(resolve, 3000); }),
    ]);
  } finally {
    window.clearTimeout(deadline);
  }
  if (isTokenExpired(token)) return;
  try {
    await api.get("auth/logout", { headers: { Authorization: `Bearer ${token}` }, timeout: 8000 });
  } catch (error) {
    if (error.response?.status !== 401) toast.warning(i18next.t("action.signOutUnconfirmed"));
  }
}

export function AuthProvider({ children }) {
  const [token, setToken] = useState(getStoredToken);
  

  /*
   * استخراج بيانات المستخدم من JWT
   */
  const user = useMemo(() => {
    if (!token) {
      return null;
    }

    return decodeJwt(token);
  }, [token]);

  /*
   * تسجيل الدخول
   */
  const login = useCallback(async ({ email, password }) => {
    const response = await api.post("auth/login", {
      email,
      password,
    }, {
      headers: { "Accept-Language": i18next.resolvedLanguage ?? i18next.language },
    });
    const accessToken = response.data.data.token;
    if (!accessToken) {
      throw new Error("Access token is missing");
    }

    /*
     * التأكد أن JWT صالح وغير منتهي
     */
    if (isTokenExpired(accessToken)) {
      throw new Error("Access token is expired");
    }

    /*
     * استخراج بيانات المستخدم
     */
    const decodedUser = decodeJwt(accessToken);

    if (!decodedUser) {
      throw new Error("Invalid access token");
    }

    if (!decodedUser.roles[0]) {
      throw new Error("User role is missing");
    }

    /*
     * تخزين JWT
     */
    const previous = localStorage.getItem(STORAGE_KEY);
    if (previous && String(decodeJwt(previous)?.sub) !== String(decodedUser.sub)) {
      // Queue cleanup before the new session can register this browser.
      void revokeSession(previous);
    }
    localStorage.setItem(STORAGE_KEY, accessToken);

    /*
     * تحديث React state
     */
    setToken(accessToken);

    return decodedUser;
  }, []);

  /*
   * تسجيل الخروج
   */
  const clearSession = useCallback(() => {
    const previous = localStorage.getItem(STORAGE_KEY);
    localStorage.removeItem(STORAGE_KEY);
    sessionStorage.removeItem(STORAGE_KEY);
    setToken(null);
    return previous;
  }, []);

  const logout = useCallback(() => {
    const previous = clearSession();
    if (previous) return revokeSession(previous);
  }, [clearSession]);

  const invalidateAccountSessions = useCallback((userId, sessionVersion) => {
    if (belongsToRevokedSession(sessionStorage.getItem(STORAGE_KEY), userId, sessionVersion)) {
      sessionStorage.removeItem(STORAGE_KEY);
    }
    const current = localStorage.getItem(STORAGE_KEY);
    if (!belongsToRevokedSession(current, userId, sessionVersion)) return false;

    clearSession();
    void revokeBrowserRegistration(current, { serverRevoked: true });
    return true;
  }, [clearSession]);

  useEffect(() => {
    const handleUnauthorized = (event) => {
      const previous = clearSession();
      if (previous) {
        void revokeBrowserRegistration(previous, { serverRevoked: true });
        if (event?.detail === TRAINING_PROGRAM_ENDED) toast.error(i18next.t("auth:trainingProgramEnded"));
      }
    };
    const handleForbidden = () => {
      const current = localStorage.getItem(STORAGE_KEY);
      if (!current || isTokenExpired(current) || !decodeJwt(current)?.roles?.[0]) handleUnauthorized();
    };
    const syncSession = (event) => {
      if (event.storageArea === localStorage && (event.key === STORAGE_KEY || event.key === null)) {
        sessionStorage.removeItem(STORAGE_KEY);
        setToken(getStoredToken());
      }
    };

    window.addEventListener("auth:unauthorized", handleUnauthorized);
    window.addEventListener("auth:forbidden", handleForbidden);
    window.addEventListener("storage", syncSession);
    return () => {
      window.removeEventListener("auth:unauthorized", handleUnauthorized);
      window.removeEventListener("auth:forbidden", handleForbidden);
      window.removeEventListener("storage", syncSession);
    };
  }, [clearSession]);


  useEffect(() => {
    if (!token) return;
    const activityKey = STORAGE_KEY + ":activity:" + user?.jti;
    let timer;
    const checkDeadline = () => {
      if (!user?.idle_seconds || !user.jti || localStorage.getItem(STORAGE_KEY) !== token) return;
      window.clearTimeout(timer);
      const last = Number(localStorage.getItem(activityKey)) || user.iat * 1000;
      const remaining = Math.min(last + user.idle_seconds * 1000, user.exp * 1000) - Date.now();
      if (remaining <= 0) {
        localStorage.removeItem(activityKey);
        window.dispatchEvent(new Event("auth:unauthorized"));
      } else {
        timer = window.setTimeout(checkDeadline, Math.min(remaining, 2147483647));
      }
    };
    const syncActivity = (event) => {
      if (event.key === activityKey) checkDeadline();
    };
    checkDeadline();
    window.addEventListener("storage", syncActivity);
    document.addEventListener("visibilitychange", checkDeadline);
    let nextReport = 0;
    const reportActivity = (event) => {
      if (user?.survey_only || !event.isTrusted || document.hidden || Date.now() < nextReport) return;
      if (localStorage.getItem(STORAGE_KEY) !== token) return;
      const sentAt = Date.now();
      nextReport = sentAt + 30_000;
      // The shared 401 interceptor clears expired sessions. Never retry on a timer.
      void api.post("auth/activity", null, { headers: { Authorization: `Bearer ${token}` } })
        .then(() => {
          if (!user?.jti || localStorage.getItem(STORAGE_KEY) !== token) return;
          if (sentAt > Number(localStorage.getItem(activityKey))) {
            localStorage.setItem(activityKey, String(sentAt));
            checkDeadline();
          }
        })
        .catch(() => {});
    };
    const events = ["pointerdown", "keydown", "wheel", "touchstart"];
    events.forEach((name) => window.addEventListener(name, reportActivity, { passive: true }));
    return () => {
      window.clearTimeout(timer);
      window.removeEventListener("storage", syncActivity);
      document.removeEventListener("visibilitychange", checkDeadline);
      events.forEach((name) => window.removeEventListener(name, reportActivity));
      if (localStorage.getItem(STORAGE_KEY) !== token) localStorage.removeItem(activityKey);
    };
  }, [token, user]);

  const value = useMemo(
    () => ({
      token,
      user,
      isAuthenticated: Boolean(token && user),
      login,
      logout,
      invalidateAccountSessions,
    }),
    [token, user, login, logout, invalidateAccountSessions],
  );

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}




export const useAuth = () => {
  const context = useContext(AuthContext);

  if (!context) {
    throw new Error("useAuth must be used inside AuthProvider");
  }

  return context;
};
