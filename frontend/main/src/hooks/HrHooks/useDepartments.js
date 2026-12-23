import { useCallback, useEffect, useState } from "react";
import { getDepartmentsApi, createDepartmentsApi, updateDepartmentApi } from "../../Api/HrApi/departmentsApi";

export default function useDepartments() {
  const [Departments, setDepartments] = useState([]);
  const [loadingCreate, setLoadingCreate] = useState(false);
  const [loading,setLoading]=useState(true)
    const [refreshing, setRefreshing] = useState(false);

  const getDepartments = useCallback(async (silent = false) => {
     if (silent) {
        setRefreshing(true);
      } else {
        setLoading(true);
      }
    try {
        const data= await  getDepartmentsApi();
        setDepartments(data.data)
     
    } finally {
       if (silent) {
          setRefreshing(false);
        } else {
          setLoading(false);
        }
    }
  }, []);

  const createDepartments = useCallback(async (formData, id) => {
    setLoadingCreate(true);
    try {
      const data = id ? await updateDepartmentApi(id, formData) : await createDepartmentsApi(formData);
      await getDepartments(true);
      return data;
    } finally {
      setLoadingCreate(false);
    }
  }, [getDepartments]);

  useEffect(() => {
    getDepartments();
  }, [getDepartments]);

  return {
    // operation
    createDepartments,
    getDepartments,
    // loading
    loading,
    loadingCreate,
    refreshing,
    // state
    Departments
  };
}
