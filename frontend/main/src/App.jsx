import { BrowserRouter } from "react-router-dom";
import { AuthProvider } from "./context/AuthContext";
import ToastNotifications from "./components/ui/ToastNotifications";
import { DataProvider } from "./data/DataContext";
import AppRouter from "./routes/AppRouter";

export default function App() {
  return (
    <BrowserRouter>
      <AuthProvider>
        <DataProvider>
          <ToastNotifications />
          <AppRouter />
        </DataProvider>
      </AuthProvider>
    </BrowserRouter>
  );
}
