import { useEffect, useState } from "react";

export default function useDebouncedValue(value, delay = 300) {
  const [applied, setApplied] = useState(value);

  useEffect(() => {
    const timer = setTimeout(() => setApplied(value), delay);
    return () => clearTimeout(timer);
  }, [value, delay]);

  return applied;
}
