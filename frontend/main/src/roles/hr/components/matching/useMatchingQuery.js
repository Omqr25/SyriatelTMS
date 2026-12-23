import { useEffect, useRef, useState } from "react";

const noPolling = () => false;

export default function useMatchingQuery(load, shouldPoll = noPolling) {
  const [revision, setRevision] = useState(0);
  const [state, setState] = useState({ loading: true });
  const lastResult = useRef(null);

  useEffect(() => {
    const request = new AbortController();
    let nextPoll;

    async function fetchData() {
      try {
        const data = await load(request.signal);
        if (request.signal.aborted) return;
        lastResult.current = data;
        setState({ data });
      } catch {
        if (request.signal.aborted) return;
        setState((current) => ({ ...current, loading: false, refreshing: false, error: true }));
      }

      if (shouldPoll(lastResult.current)) {
        nextPoll = window.setTimeout(fetchData, 4000);
      }
    }

    fetchData();
    return () => {
      request.abort();
      window.clearTimeout(nextPoll);
    };
  }, [load, shouldPoll, revision]);

  function refresh() {
    setState((current) => ({ ...current, refreshing: true }));
    setRevision((value) => value + 1);
  }

  return { ...state, refresh };
}
