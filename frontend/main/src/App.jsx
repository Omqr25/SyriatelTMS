import { BrowserRouter } from "react-router-dom";
import { AuthProvider } from "./context/AuthContext";
import BellFeedback from "../../feedback/BellFeedback";
import { useTranslation } from "react-i18next";
import { DataProvider } from "./data/DataContext";
import AppRouter from "./routes/AppRouter";

export default function App() {
  const { i18n } = useTranslation();
  return (
    <BrowserRouter>
      <AuthProvider>
        <DataProvider>
          <BellFeedback rtl={i18n.dir() === "rtl"}>
            <AppRouter />
          </BellFeedback>
        </DataProvider>
      </AuthProvider>
    </BrowserRouter>
  );
}
