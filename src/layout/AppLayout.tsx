import { SidebarProvider, useSidebar } from "@/context/SidebarContext";
import NotificationProvider from "@/context/NotificationProvider";
import { cn } from "@/utils";
import { Outlet } from "react-router";
import AppHeader from "./AppHeader";
import { useGreetingCampaign } from "@/hooks/useGreetingCampaign";
import ChristmasGiftButton from "@/components/christmas/ChristmasGiftButton";
import ChristmasGreeting from "@/components/christmas/ChristmasGreeting";
import NewYearGiftButton from "@/components/newyear/NewYearGiftButton";
import NewYearGreeting from "@/components/newyear/NewYearGreeting";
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
  const campaign = useGreetingCampaign();
  const supported = typeof HTMLDialogElement !== "undefined" && typeof HTMLDialogElement.prototype.showModal === "function";
  const christmas = campaign.name === "christmas";
  const gift = supported && campaign.active && (
    christmas ? <ChristmasGiftButton campaign={campaign} /> : <NewYearGiftButton campaign={campaign} />
  );

  return (
    <div
      className={cn(
        "min-h-screen xl:flex",
        gift && christmas && "christmas-season",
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
      {supported && campaign.visible && (
        christmas ? <ChristmasGreeting campaign={campaign} /> : (
          <NewYearGreeting campaign={campaign} index={campaign.index} />
        )
      )}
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
