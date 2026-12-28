import { SidebarProvider, useSidebar } from "@/context/SidebarContext";
import NotificationProvider from "@/context/NotificationProvider";
import { cn } from "@/utils";
import { Outlet } from "react-router";
import AppHeader from "./AppHeader";
import { useChristmasCampaign } from "@/hooks/useChristmasCampaign";
import ChristmasGiftButton from "@/components/christmas/ChristmasGiftButton";
import ChristmasGreeting from "@/components/christmas/ChristmasGreeting";
import KpsChatBubble from "@/components/chat/KpsChatBubble";
import type { WorkspaceId } from "@/types/workspace";
import SpaSidebar from "@/features/spa/components/SpaSidebar";
import AppSidebar from "./AppSidebar";
import Backdrop from "./Backdrop";

type LayoutProps = React.PropsWithChildren<{
  workspace?: WorkspaceId;
  header?: (gift: React.ReactNode) => React.ReactNode;
}>;

const LayoutContent = ({
  workspace = "internal",
  header,
  children,
}: LayoutProps) => {
  const { isExpanded, isHovered, isMobileOpen } = useSidebar();
  const christmas = useChristmasCampaign();
  const supported = typeof HTMLDialogElement !== "undefined" && typeof HTMLDialogElement.prototype.showModal === "function";
  const gift = supported && christmas.active && <ChristmasGiftButton campaign={christmas} />;

  return (
    <div
      className={cn(
        "min-h-screen xl:flex",
        gift && "christmas-season",
        workspace === "spa" && "bg-gray-50 dark:bg-gray-950",
      )}
    >
      {workspace === "spa" ? <SpaSidebar /> : <AppSidebar />}
      <Backdrop />

      <div
        className={cn(
          "min-w-0 flex-1 xl:transition-[margin] xl:duration-300 xl:ease-in-out",
          isExpanded || isHovered ? "xl:ms-72.5" : "xl:ms-22.5",
          isMobileOpen ? "ms-0" : "",
        )}
      >
        {header ? (
          header(gift)
        ) : (
          <AppHeader workspace={workspace} gift={gift} />
        )}
        <main className="mx-auto w-full max-w-375 p-4 md:p-6">
          {children ?? <Outlet />}
          {workspace === "internal" && <KpsChatBubble />}
        </main>
      </div>
      {supported && christmas.visible && <ChristmasGreeting campaign={christmas} />}
    </div>
  );
};

const AppLayout = ({ workspace, header, children }: LayoutProps) => {
  return (
    <NotificationProvider>
      <SidebarProvider>
        <LayoutContent workspace={workspace} header={header}>
          {children}
        </LayoutContent>
      </SidebarProvider>
    </NotificationProvider>
  );
};

export default AppLayout;
