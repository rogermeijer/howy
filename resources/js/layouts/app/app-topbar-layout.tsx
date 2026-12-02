import { Link, router, usePage } from '@inertiajs/react';
import { Bell, Search } from 'lucide-react';
import { useAccountUpdates } from '@/hooks/use-account-updates';
import { useTranslations } from '@/hooks/use-translations';
import type { PropsWithChildren } from 'react';
import { AccountSwitcher } from '@/components/account-switcher';
import { HowyLogo } from '@/components/brand/howy-logo';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { UserMenuContent } from '@/components/user-menu-content';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useInitials } from '@/hooks/use-initials';
import { cn } from '@/lib/utils';
import { inbox, knowledge } from '@/routes';
import activity from '@/routes/activity';
import colleagues from '@/routes/colleagues';
import knowledgeRoutes from '@/routes/knowledge';
import type { Auth } from '@/types';

function TopBar() {
    const t = useTranslations();
    const { auth, knowledge: knowledgeCounts } = usePage<{
        auth: Auth;
        knowledge: { awaitingApproval: number };
    }>().props;
    const awaitingApproval = knowledgeCounts?.awaitingApproval ?? 0;

    // The count follows what comes to wait, wherever it comes from.
    useAccountUpdates('approvals', ['knowledge']);

    // Titles are English source strings, translated where they are rendered.
    // The knowledge base counts what waits for approval, documents and mail
    // alike; none, no badge. Activity and colleagues are for the account's admins.
    const navItems = [
        { title: 'Inbox', href: inbox(), badge: null },
        {
            title: 'Knowledge base',
            href: knowledge(),
            badge:
                awaitingApproval > 0
                    ? {
                          count: awaitingApproval,
                          label: t(':count waiting for approval', {
                              count: awaitingApproval,
                          }),
                      }
                    : null,
        },
        ...(auth.isAccountAdmin
            ? [
                  { title: 'Activity', href: activity.index(), badge: null },
                  {
                      title: 'Colleagues',
                      href: colleagues.index(),
                      badge: null,
                  },
              ]
            : []),
    ];

    const { isCurrentOrParentUrl } = useCurrentUrl();
    const getInitials = useInitials();

    return (
        <header className="sticky top-0 z-40 flex h-16 items-center gap-3 border-b border-cc-border bg-white/90 px-4 backdrop-blur-md lg:gap-9 lg:px-10">
            <Link
                href={inbox()}
                aria-label={t('Howy home')}
                className="shrink-0"
            >
                <HowyLogo size={24} />
            </Link>

            <nav
                aria-label={t('Main menu')}
                className="flex h-16 flex-1 [scrollbar-width:none] items-center gap-1 overflow-x-auto [&::-webkit-scrollbar]:hidden"
            >
                {navItems.map((item) => {
                    const active = isCurrentOrParentUrl(item.href);

                    return (
                        <Link
                            key={item.title}
                            href={item.href}
                            className={cn(
                                'flex h-16 shrink-0 items-center gap-2 border-b-2 px-3 text-sm transition-colors',
                                active
                                    ? 'border-cc-accent font-semibold text-cc-ink'
                                    : 'border-transparent font-medium text-cc-subtle hover:text-cc-ink',
                            )}
                        >
                            {t(item.title)}
                            {item.badge !== null && (
                                <span
                                    aria-label={item.badge.label}
                                    className={cn(
                                        'inline-flex h-5 min-w-5 items-center justify-center rounded-full px-1.5 text-[11px] font-semibold',
                                        active
                                            ? 'bg-cc-ink text-cc-bg'
                                            : 'bg-cc-raised text-cc-ink',
                                    )}
                                >
                                    {item.badge.count}
                                </span>
                            )}
                        </Link>
                    );
                })}
            </nav>

            {/* Search, notifications and the account menu sit together as one
                group: the header's wide gap only separates logo, nav and this. */}
            <div className="flex shrink-0 items-center gap-2">
                <form
                    role="search"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const q = new FormData(event.currentTarget).get('q');

                        if (typeof q === 'string' && q.trim() !== '') {
                            router.get(knowledgeRoutes.search().url, { q });
                        }
                    }}
                    className="hidden h-10 w-[300px] shrink-0 items-center gap-2.5 rounded-full border-[1.5px] border-cc-border bg-cc-panel px-3.5 text-cc-subtle focus-within:border-cc-ink lg:flex"
                >
                    <Search className="size-4 shrink-0" />
                    <input
                        type="search"
                        name="q"
                        placeholder={t('Search emails and knowledge')}
                        aria-label={t('Search')}
                        className="min-w-0 flex-1 border-none bg-transparent text-sm text-cc-ink outline-none placeholder:text-cc-subtle"
                    />
                </form>

                <button
                    type="button"
                    aria-label={t('Notifications')}
                    className="hidden size-10 shrink-0 cursor-pointer items-center justify-center rounded-full border-[1.5px] border-cc-border bg-cc-panel text-cc-ink transition-colors hover:border-cc-border-strong sm:flex"
                >
                    <Bell className="size-[18px]" />
                </button>

                <AccountSwitcher />

                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <button
                            type="button"
                            aria-label={t('Account: :name', {
                                name: auth.user.name,
                            })}
                            className="flex size-10 shrink-0 cursor-pointer items-center justify-center rounded-full bg-cc-ink text-[13px] font-semibold text-cc-bg"
                        >
                            {getInitials(auth.user.name)}
                        </button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" className="w-56">
                        <UserMenuContent user={auth.user} />
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
        </header>
    );
}

export default function AppTopbarLayout({ children }: PropsWithChildren) {
    return (
        <div className="min-h-svh bg-cc-bg text-cc-ink">
            <TopBar />
            <main className="mx-auto w-full max-w-[1400px] px-4 py-8 lg:px-10 lg:py-10">
                {children}
            </main>
        </div>
    );
}
