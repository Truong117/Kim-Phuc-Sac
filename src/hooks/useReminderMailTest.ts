import { useEffect, useRef, useState } from "react";
import { ApiServiceError } from "@/services/apiClient";
import {
  getReminderTestPreview,
  getReminderTestStatus,
  sendReminderTest,
  processReminderTest,
  type ReminderTestPreview,
  type MailHistoryEntry,
} from "@/services/mailService";

type Pending = { recipientId: string; key: string; fingerprint: string };
function read(storageKey: string): Pending | null {
  try {
    const value = JSON.parse(sessionStorage.getItem(storageKey) || "null");
    return value &&
      /^\d+$/.test(value.recipientId) &&
      /^[a-f0-9-]{36}$/i.test(value.key) &&
      /^[a-f0-9]{64}$/.test(value.fingerprint)
      ? value
      : null;
  } catch {
    return null;
  }
}

export function useReminderMailTest(
  storageKey: string,
  onBusyChange: (busy: boolean) => void,
  onComplete: () => Promise<void>,
) {
  const [pending, setPending] = useState(() => read(storageKey));
  const [recipientId, setRecipientId] = useState(
    () => pending?.recipientId || "",
  );
  const [preview, setPreview] = useState<ReminderTestPreview | null>(null);
  const [result, setResult] = useState<MailHistoryEntry | null>(null);
  const [statusKnown, setStatusKnown] = useState(() => !pending);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const running = useRef(false);
  const mounted = useRef(true);
  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
      onBusyChange(false);
    };
  }, [onBusyChange]);

  function persist(value: Pending | null): boolean {
    try {
      if (value) sessionStorage.setItem(storageKey, JSON.stringify(value));
      else sessionStorage.removeItem(storageKey);
      setPending(value);
      return true;
    } catch {
      setError("reminderTest.storageError");
      return false;
    }
  }
  async function run(action: () => Promise<void>) {
    if (running.current) return;
    running.current = true;
    setBusy(true);
    onBusyChange(true);
    setError("");
    try {
      await action();
    } finally {
      running.current = false;
      if (mounted.current) {
        setBusy(false);
        onBusyChange(false);
      }
    }
  }
  async function load(record: Pending | null = pending) {
    await run(async () => {
      try {
        const [template, status] = await Promise.all([
          getReminderTestPreview(),
          record
            ? getReminderTestStatus(record.key).catch((cause: unknown) => {
                if (cause instanceof ApiServiceError && cause.status === 404)
                  return null;
                throw cause;
              })
            : Promise.resolve(null),
        ]);
        if (!mounted.current) return;
        setPreview(template.data);
        setResult(status?.data || null);
        setStatusKnown(true);
      } catch {
        if (mounted.current) setError("reminderTest.loadError");
      }
    });
  }
  async function send() {
    if (
      !preview ||
      !recipientId ||
      !statusKnown ||
      (result && result.status !== "queued")
    )
      return;
    await run(async () => {
      const record = pending || {
        recipientId,
        key: crypto.randomUUID(),
        fingerprint: preview.fingerprint,
      };
      if (!persist(record)) return; // Keep the same key across timeout, reload and double-click.
      setStatusKnown(false);
      try {
        const response = result
          ? await processReminderTest(result.id)
          : await sendReminderTest(
              record.recipientId,
              record.key,
              record.fingerprint,
            );
        if (!mounted.current) return;
        setResult(response.data);
        setStatusKnown(true);
      } catch (cause) {
        if (!mounted.current) return;
        if (cause instanceof ApiServiceError && cause.status === 422) {
          // Server validation happens before queueing; no mail was sent.
          persist(null);
          setResult(null);
          setPreview(null);
          setStatusKnown(true);
          setError("reminderTest.validationError");
        } else if (cause instanceof ApiServiceError && cause.status === 429) {
          setStatusKnown(true);
          setError("reminderTest.cooldown");
        } else setError("reminderTest.uncertain");
      }
      if (mounted.current) await onComplete();
    });
  }
  async function newTest() {
    if (
      running.current ||
      !result ||
      !["accepted", "failed", "cancelled"].includes(result.status)
    )
      return;
    if (!persist(null)) return;
    setResult(null);
    setPreview(null);
    setStatusKnown(true);
    await load(null);
  }
  return {
    recipientId,
    select: setRecipientId,
    preview,
    result,
    pending,
    statusKnown,
    busy,
    error,
    load,
    send,
    newTest,
  };
}
