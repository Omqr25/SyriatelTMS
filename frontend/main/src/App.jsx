import { BrowserRouter } from "react-router-dom";
import { AuthProvider } from "./context/AuthContext";
import BellFeedback from "./feedback/BellFeedback";
import { useTranslation } from "react-i18next";
import AppRouter from "./routes/AppRouter";

export default function App() {
  const { i18n } = useTranslation();
  return (
    <BrowserRouter>
      <AuthProvider>
        <BellFeedback rtl={i18n.dir() === "rtl"}>
          <AppRouter />
        </BellFeedback>
      </AuthProvider>
    </BrowserRouter>
  );
}
