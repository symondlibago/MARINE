import { useState, useEffect } from "react";
import { Link, useLocation } from "wouter";
import { LayoutDashboard, FileText, Ship, ShoppingCart, BarChart3, Users, LogOut, Tag, Truck, Undo2, UserCog, Send, Receipt, Wallet, PanelLeftClose, PanelLeftOpen, BookUser, Hash, ArrowLeftRight, Calculator, FileMinus, HardDrive } from "lucide-react";
import { authAPI } from "@/pages/api";
import { cn } from "@/lib/utils";
import { canSee, pageForPath } from "./ui/pages";
import BookBadge from "./ui/BookBadge";

const NAV = [
  { label: "Dashboard", to: "/", icon: LayoutDashboard },
  { label: "Enquiries", to: "/enquiries", icon: FileText },
  { label: "Offers", to: "/offers", icon: Tag },
  { label: "Delivery Orders", to: "/delivery-orders", icon: Truck },
  { label: "Invoices", to: "/invoices", icon: Receipt },
  { label: "Credit Memos", to: "/credit-memos", icon: FileMinus },
  { label: "Purchase Orders", to: "/purchase-orders", icon: ShoppingCart },
  { label: "Return Notes", to: "/return-notes", icon: Undo2 },
  { label: "Accounting", to: "/accounting", icon: Calculator },
  { label: "Reports", to: "/reports", icon: BarChart3 },
  { label: "Statements", to: "/statements", icon: BookUser },
  { label: "Operating Expenses", to: "/operating-expenses", icon: Wallet },
  { label: "Customers", to: "/customers", icon: Users },
  { label: "Vendors", to: "/vendors", icon: Ship },
  { label: "Sent Log", to: "/sent-log", icon: Send },
  { label: "Local Backup", to: "/local-backup", icon: HardDrive },
  { label: "Manage Staff", to: "/staff", icon: UserCog, superAdminOnly: true },
  { label: "Numbering", to: "/numbering", icon: Hash, superAdminOnly: true },
];

export default function PortalLayout({ user, children }) {
  const [location] = useLocation();
  // Only the screens this user was given. The server refuses the rest anyway;
  // leaving them out just saves a click that would end in "no access".
  const nav = NAV.filter((item) =>
    item.superAdminOnly ? user?.role === "super_admin" : canSee(user, pageForPath(item.to))
  );

  // Collapsed state is remembered across page loads.
  const [collapsed, setCollapsed] = useState(() => {
    try { return localStorage.getItem("portal_sidebar_collapsed") === "1"; } catch { return false; }
  });
  useEffect(() => {
    try { localStorage.setItem("portal_sidebar_collapsed", collapsed ? "1" : "0"); } catch { /* ignore */ }
  }, [collapsed]);

  const handleLogout = async () => {
    try {
      await authAPI.logout();
    } catch (e) {
      // ignore — clear client state regardless
    }
    window.location.assign("/");
  };

  return (
    <div className="flex min-h-screen bg-slate-50 text-[#28364b]">
      <aside
        className={cn(
          "sticky top-0 z-30 hidden h-screen shrink-0 flex-col self-start border-r border-slate-200 bg-white transition-[width] duration-200 md:flex",
          collapsed ? "w-16" : "w-64"
        )}
      >
        <div className={cn("flex h-16 items-center border-b border-slate-200", collapsed ? "justify-center px-2" : "gap-2.5 px-5")}>
          <img src="/logo.png" alt="Matria Marine" className="h-9 w-9 shrink-0 object-contain" />
          {!collapsed && (
            <div className="flex flex-col leading-none">
              <span className="text-sm font-bold tracking-[0.15em] text-[#28364b]">MATRIA</span>
              <span className="text-[9px] tracking-[0.18em] text-slate-400">MARINE SERVICES</span>
            </div>
          )}
        </div>
        <nav className="flex-1 space-y-1 overflow-y-auto p-3">
          {nav.map((item) => {
            const active = item.to === "/" ? location === "/" : location.startsWith(item.to);
            const Icon = item.icon;
            return (
              <Link
                key={item.label}
                href={item.to}
                title={collapsed ? item.label : undefined}
                className={cn(
                  "flex items-center rounded-lg px-3 py-2 text-sm font-medium transition-colors",
                  collapsed ? "justify-center" : "gap-3",
                  active ? "bg-[#28364b] text-white" : "text-slate-600 hover:bg-slate-100"
                )}
              >
                <Icon className="h-4 w-4 shrink-0" />
                {!collapsed && <span>{item.label}</span>}
              </Link>
            );
          })}
        </nav>
        <div className="space-y-1 border-t border-slate-200 p-3">
          {/* The way back into the fleet's stores. Inventory links here, and
              without this the trip is one-way: somebody who crosses over has
              to retype the URL to get home.

              Gated on `scope` rather than a role string — the same field the
              module itself routes on, from VesselAccess::scope. A master or a
              cook never reaches this layout at all, so this is really about
              the office, but the condition says what it means. */}
          {user?.scope === "office" && (
            <a
              href="/inventory/vessels"
              title={collapsed ? "Vessel provisions" : undefined}
              className={cn(
                "flex items-center rounded-lg px-3 py-2 text-xs font-medium text-slate-500 transition-colors hover:bg-slate-100",
                collapsed ? "justify-center" : "gap-2"
              )}
            >
              <Ship className="h-4 w-4 shrink-0" />
              {!collapsed && <span>Vessel provisions</span>}
            </a>
          )}
          {/* Payroll is a separate operation with its own screens, but the same
              staff login — the same way Inventory links back to here. Shown
              only to someone given Payroll: it holds every salary. */}
          {canSee(user, "payroll") && (
            <a
              href="/payroll"
              title={collapsed ? "Payroll" : undefined}
              className={cn(
                "flex items-center rounded-lg px-3 py-2 text-xs font-medium text-slate-500 transition-colors hover:bg-slate-100",
                collapsed ? "justify-center" : "gap-2"
              )}
            >
              <ArrowLeftRight className="h-4 w-4 shrink-0" />
              {!collapsed && <span>Payroll</span>}
            </a>
          )}
          <button
            onClick={() => setCollapsed((c) => !c)}
            title={collapsed ? "Expand sidebar" : "Collapse sidebar"}
            className={cn(
              "flex w-full items-center rounded-lg px-3 py-2 text-xs font-medium text-slate-500 transition-colors hover:bg-slate-100",
              collapsed ? "justify-center" : "gap-2"
            )}
          >
            {collapsed ? <PanelLeftOpen className="h-4 w-4 shrink-0" /> : <><PanelLeftClose className="h-4 w-4 shrink-0" /> <span>Collapse</span></>}
          </button>
        </div>
      </aside>

      <div className="flex min-w-0 flex-1 flex-col">
        <header className="sticky top-0 z-20 flex h-16 items-center justify-between border-b border-slate-200 bg-white px-6">
          <div className="flex items-center gap-2">
            <img src="/logo.png" alt="Matria Marine" className="h-7 w-7 object-contain md:hidden" />
            <span className="text-sm text-slate-500">Procurement &amp; Quotations</span>
          </div>
          <div className="flex items-center gap-4">
            <BookBadge />
            <span className="text-sm font-medium">{user?.name}</span>
            <button
              onClick={handleLogout}
              className="flex items-center gap-1 text-sm text-slate-600 hover:text-[#28364b]"
            >
              <LogOut className="h-4 w-4" /> Logout
            </button>
          </div>
        </header>
        <main className="flex-1 p-6">{children}</main>
      </div>
    </div>
  );
}
