import BrandMark from "@/components/common/BrandMark";
import { useSidebar } from "@/context/SidebarContext";
import { useAuthorization } from "@/hooks/useAuthorization";
import { websiteLeadsEnabled } from "@/services/websiteLeadService";
import {
  AiIcon,
  BoxCubeIcon,
  CalenderIcon,
  CartIcon,
  ChatIcon,
  CloseIcon,
  DocsIcon,
  GridIcon,
  HorizontaLDots,
  MultiUserIcon,
  PlugInIcon,
  SettingsAltIcon,
  TaskIcon,
  UserCircleIcon,
} from "@/icons";
import type { NavigationKey } from "@/types/authorization";
import { cn } from "@/utils";
import { useEffect } from "react";
import { useTranslation } from "react-i18next";
import { Link, useLocation } from "react-router";

interface NavItem {
  navigationKey: NavigationKey;
  nameKey: string;
  icon: React.ReactNode;
  path: string;
  matchChildren?: boolean;
  activePaths?: string[];
  excludedChildPaths?: string[];
}

interface NavGroup {
  labelKey?: string;
  items: NavItem[];
}

const navGroups: NavGroup[] = [
  {
    items: [
      {
        navigationKey: "dashboard",
        nameKey: "dashboard",
        icon: <GridIcon fontSize={24} />,
        path: "/",
      },
    ],
  },
  {
    labelKey: "work",
    items: [
      {
        navigationKey: "reports.new",
        nameKey: "newReport",
        icon: <DocsIcon fontSize={24} />,
        path: "/reports/new",
        activePaths: ["/reports/makeup/new"],
      },
      {
        navigationKey: "reports.history",
        nameKey: "reportHistory",
        icon: <CalenderIcon fontSize={24} />,
        path: "/reports",
        matchChildren: true,
        excludedChildPaths: [
          "/reports/new",
          "/reports/makeup/new",
          "/reports/my-weekly-summary",
          "/reports/my-summary",
        ],
      },
      {
        navigationKey: "reports.history",
        nameKey: "personalWeeklyReport",
        icon: <CalenderIcon fontSize={24} />,
        path: "/reports/my-summary",
        activePaths: ["/reports/my-weekly-summary"],
      },
      {
        navigationKey: "tasks",
        nameKey: "tasks",
        icon: <TaskIcon fontSize={24} />,
        path: "/tasks",
        matchChildren: true,
        activePaths: ["/weekly-plans"],
      },
    ],
  },
  {
    labelKey: "business",
    items: [
      {
        navigationKey: "customers",
        nameKey: "customers",
        icon: <UserCircleIcon fontSize={24} />,
        path: "/customers",
        activePaths: ["/website-leads"],
        matchChildren: true,
      },
      {
        navigationKey: "products",
        nameKey: "products",
        icon: <BoxCubeIcon fontSize={24} />,
        path: "/products",
      },
      {
        navigationKey: "orders",
        nameKey: "orders",
        icon: <CartIcon fontSize={24} />,
        path: "/orders",
      },
    ],
  },
  {
    labelKey: "aiCenter",
    items: [
      {
        navigationKey: "social.analytics",
        nameKey: "socialAnalytics",
        icon: <GridIcon fontSize={24} />,
        path: "/social-analytics/facebook",
      },
      {
        navigationKey: "ai.dashboard",
        nameKey: "aiDashboard",
        icon: <GridIcon fontSize={24} />,
        path: "/ai/dashboard",
      },
      {
        navigationKey: "ai.insights",
        nameKey: "aiInsights",
        icon: <AiIcon fontSize={24} />,
        path: "/ai/insights",
      },
      {
        navigationKey: "ai.costs",
        nameKey: "aiCosts",
        icon: <GridIcon fontSize={24} />,
        path: "/ai/costs",
      },
      {
        navigationKey: "ai.assistant",
        nameKey: "aiAssistant",
        icon: <ChatIcon fontSize={24} />,
        path: "/ai/assistant",
      },
    ],
  },
  {
    labelKey: "system",
    items: [
      {
        navigationKey: "employees",
        nameKey: "employees",
        icon: <MultiUserIcon fontSize={24} />,
        path: "/employees",
        matchChildren: true,
      },
      {
        navigationKey: "integrations",
        nameKey: "integrations",
        icon: <PlugInIcon fontSize={24} />,
        path: "/integrations",
      },
      {
        navigationKey: "settings",
        nameKey: "settings",
        icon: <SettingsAltIcon fontSize={24} />,
        path: "/settings",
      },
    ],
  },
];

export default function AppSidebar() {
  const { isExpanded, isMobileOpen, isHovered, setIsHovered, setIsMobileOpen } =
    useSidebar();
  const { t } = useTranslation();
  const { canNavigate } = useAuthorization();
  const location = useLocation();
  const showContent = isExpanded || isHovered || isMobileOpen;
  const leadsOnly =
    !canNavigate("customers") &&
    websiteLeadsEnabled &&
    canNavigate("website-leads");
  const groups = leadsOnly
    ? navGroups.map((group) => ({
        ...group,
        items: group.items.map((item): NavItem =>
          item.navigationKey === "customers"
            ? {
                ...item,
                navigationKey: "website-leads",
                path: "/website-leads",
              }
            : item,
        ),
      }))
    : navGroups;
  const visibleNavGroups = groups
    .map((group) => ({
      ...group,
      items: group.items.filter((item) => canNavigate(item.navigationKey)),
    }))
    .filter((group) => group.items.length > 0);

  useEffect(() => {
    if (isMobileOpen) {
      setIsMobileOpen(false);
    }
    // Close the mobile navigation whenever the current route changes.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [location.pathname]);

  const isActive = (item: NavItem) => {
    const paths = [item.path, ...(item.activePaths ?? [])];

    if (
      !paths.some(
        (path) =>
          location.pathname === path ||
          (item.matchChildren && location.pathname.startsWith(`${path}/`)),
      )
    ) {
      return false;
    }

    return !item.excludedChildPaths?.some(
      (path) =>
        location.pathname === path || location.pathname.startsWith(`${path}/`),
    );
  };

  return (
    <aside
      className={cn(
        "fixed inset-s-0 top-0 z-999999 flex h-screen flex-col border-e border-gray-200 bg-white px-5 text-gray-900 transition-all duration-300 ease-in-out xl:translate-x-0 xl:rtl:translate-x-0 dark:border-gray-800 dark:bg-gray-900",
        isExpanded || isMobileOpen ? "w-72.5" : isHovered ? "w-72.5" : "w-22.5",
        isMobileOpen
          ? "translate-x-0"
          : "-translate-x-full rtl:translate-x-full",
      )}
      onMouseEnter={() => !isExpanded && setIsHovered(true)}
      onMouseLeave={() => setIsHovered(false)}
    >
      <div
        className={cn(
          "-mx-5 flex items-center justify-between bg-sidebar-accent px-5 py-7",
          !isExpanded && !isHovered && "xl:justify-center",
        )}
      >
        <Link to="/" aria-label={t("workspace.internal")}>
          <BrandMark
            compact={!showContent}
            inverted
            subtitle={t("workspace.internal")}
          />
        </Link>

        {isMobileOpen && (
          <button
            type="button"
            onClick={() => setIsMobileOpen(false)}
            aria-label={t("header.closeSidebar")}
            className="flex size-10 items-center justify-center rounded-lg text-white/80 transition-colors hover:bg-white/10 hover:text-white xl:hidden"
          >
            <CloseIcon className="size-5" />
          </button>
        )}
      </div>

      <div className="no-scrollbar flex flex-col overflow-y-auto pt-5 pb-8 duration-300 ease-linear">
        <nav>
          <div className="flex flex-col gap-5">
            {visibleNavGroups.map((group, groupIndex) => (
              <div key={group.labelKey ?? `primary-${groupIndex}`}>
                {group.labelKey && (
                  <h2
                    className={cn(
                      "mb-2.5 flex min-h-5 items-center text-theme-xs font-semibold tracking-wider text-gray-400 uppercase",
                      !isExpanded && !isHovered
                        ? "xl:justify-center"
                        : "justify-start",
                    )}
                  >
                    {showContent ? (
                      t(`sidebar.groups.${group.labelKey}`)
                    ) : (
                      <HorizontaLDots className="size-6" />
                    )}
                  </h2>
                )}

                <ul className="flex flex-col gap-1">
                  {group.items.map((item) => {
                    const active = isActive(item);

                    return (
                      <li key={item.path}>
                        <Link
                          to={item.path}
                          aria-current={active ? "page" : undefined}
                          title={
                            showContent
                              ? undefined
                              : t(`sidebar.items.${item.nameKey}`)
                          }
                          className={cn(
                            "group menu-item",
                            active ? "menu-item-active" : "menu-item-inactive",
                            !showContent && "xl:justify-center",
                          )}
                        >
                          <span
                            className={cn(
                              "menu-item-icon-size",
                              active
                                ? "menu-item-icon-active"
                                : "menu-item-icon-inactive",
                            )}
                          >
                            {item.icon}
                          </span>
                          {showContent && (
                            <span className="menu-item-text">
                              {t(`sidebar.items.${item.nameKey}`)}
                            </span>
                          )}
                        </Link>
                      </li>
                    );
                  })}
                </ul>
              </div>
            ))}
          </div>
        </nav>
      </div>
    </aside>
  );
}
