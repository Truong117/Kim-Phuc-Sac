import { useSyncExternalStore } from "react";

// Keep the master/detail layout aligned with the lg breakpoint.
const media = window.matchMedia("(min-width: 64rem)");
const subscribe = (notify: () => void) => {
  media.addEventListener("change", notify);
  return () => media.removeEventListener("change", notify);
};

export const useCustomerSplitView = () =>
  useSyncExternalStore(subscribe, () => media.matches);
