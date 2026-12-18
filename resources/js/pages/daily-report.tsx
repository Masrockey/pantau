import { Head, router } from '@inertiajs/react';
import { Button as AntButton, Input as AntInput, Select as AntSelect, Tag as AntTag } from 'antd';
import {
    AlertTriangle,
    ArrowDown,
    ArrowUp,
    ArrowUpDown,
    Calendar,
    Check,
    CheckCircle2,
    ChevronDown,
    ClipboardList,
    Copy,
    Download,
    MessageSquareText,
    Search,
    Star,
    X,
} from 'lucide-react';
import React from 'react';
import {
    isTypeDealerUrlKey,
    TypeDealerFilterSelect,
    type TypeDealerOptionsData,
} from '@/components/dashboard/type-dealer-filter';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { dashboard } from '@/routes';
import dailyReportRoute, { index as dailyReportIndex } from '@/routes/daily-report';

export interface DailyReportGroupSummary {
    dealer_count: number;
    rating_gmb: number | null;
    jumlah_review: number;
    total_review_all: number;
    below_target_count: number;
}

export interface DailyReportDealerBelowTarget {
    id: number;
    kode_dealer: string;
    nama_dealer: string;
    type_dealer?: string | null;
    star_rate: number | null;
    gap_to_target: number | null;
    jumlah_review: number;
    total_review_all: number;
}

export interface DailyReportDealerOption {
    id: number;
    kode_dealer: string;
    nama_dealer: string;
    type_dealer?: string | null;
}

interface DailyReportPageProps {
    h123: DailyReportGroupSummary;
    h23: DailyReportGroupSummary;
    dealersBelowTarget: DailyReportDealerBelowTarget[];
    totalFilteredDealers: number;
    targetRating?: number;
    dealersList: DailyReportDealerOption[];
    availableMonths: string[];
    activeMonth: string | null;
    startDate?: string | null;
    endDate?: string | null;
    activeRangeLabel?: string | null;
    isDateRangeActive?: boolean;
    selectedDealerId: string;
    availableTypeDealers?: string[];
    selectedTypeDealers?: string[];
    hasEmptyTypeDealer?: boolean;
    isGlobal: boolean;
    userRole: string;
}

type SortKey = keyof DailyReportDealerBelowTarget;

function formatMonthLabel(ym: string | null | undefined): string {
    if (!ym) return '';
    if (ym === 'all' || ym.toLowerCase() === 'all') return 'Semua Tanggal';
    const parts = ym.split('-');
    if (parts.length !== 2) return ym;
    const [year, month] = parts;
    const monthNames = [
        'Januari',
        'Februari',
        'Maret',
        'April',
        'Mei',
        'Juni',
        'Juli',
        'Agustus',
        'September',
        'Oktober',
        'November',
        'Desember',
    ];
    const monthIdx = parseInt(month, 10) - 1;
    return `${monthNames[monthIdx] ?? month} ${year}`;
}

function formatDateShort(dateStr?: string | null): string {
    if (!dateStr) return '';
    const parts = dateStr.split('-');
    if (parts.length !== 3) return dateStr;
    const [y, m, d] = parts;
    const monthNames = [
        'Jan',
        'Feb',
        'Mar',
        'Apr',
        'Mei',
        'Jun',
        'Jul',
        'Agu',
        'Sep',
        'Okt',
        'Nov',
        'Des',
    ];
    const mIdx = parseInt(m, 10) - 1;
    return `${parseInt(d, 10)} ${monthNames[mIdx] ?? m} ${y}`;
}

function formatDateToYMD(d: Date): string {
    const year = d.getFullYear();
    const month = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

export default function DailyReportPage({
    h123,
    h23,
    dealersBelowTarget = [],
    totalFilteredDealers = 0,
    targetRating = 4.8,
    dealersList = [],
    availableMonths = [],
    activeMonth = null,
    startDate = null,
    endDate = null,
    activeRangeLabel = null,
    isDateRangeActive = false,
    selectedDealerId = '',
    availableTypeDealers = [],
    selectedTypeDealers = [],
    hasEmptyTypeDealer = false,
    isGlobal = false,
}: DailyReportPageProps) {
    const [search, setSearch] = React.useState('');
    const [sortKey, setSortKey] = React.useState<SortKey>('star_rate');
    const [sortDir, setSortDir] = React.useState<'asc' | 'desc'>('asc');
    const [copied, setCopied] = React.useState(false);

    const [isDatePickerOpen, setIsDatePickerOpen] = React.useState(false);
    const datePickerRef = React.useRef<HTMLDivElement>(null);
    const [customStart, setCustomStart] = React.useState(startDate || '');
    const [customEnd, setCustomEnd] = React.useState(endDate || '');

    const [typeDealerFilter, setTypeDealerFilter] = React.useState<string[]>(selectedTypeDealers);
    const selectedTypeDealersKey = selectedTypeDealers.join('\0');

    React.useEffect(() => {
        setTypeDealerFilter(selectedTypeDealers);
    }, [selectedTypeDealersKey, selectedTypeDealers]);

    React.useEffect(() => {
        setCustomStart(startDate || '');
        setCustomEnd(endDate || '');
    }, [startDate, endDate]);

    React.useEffect(() => {
        const handleClickOutside = (event: MouseEvent) => {
            if (datePickerRef.current && !datePickerRef.current.contains(event.target as Node)) {
                setIsDatePickerOpen(false);
            }
        };
        if (isDatePickerOpen) {
            document.addEventListener('mousedown', handleClickOutside);
        }
        return () => {
            document.removeEventListener('mousedown', handleClickOutside);
        };
    }, [isDatePickerOpen]);

    const typeDealerOptions = React.useMemo<TypeDealerOptionsData>(() => {
        const uniqueTypes = new Set<string>(
            availableTypeDealers.map((t) => t.trim()).filter(Boolean),
        );

        return {
            values: Array.from(uniqueTypes).sort((a, b) => a.localeCompare(b)),
            hasEmpty: hasEmptyTypeDealer || selectedTypeDealers.includes('__empty__'),
        };
    }, [availableTypeDealers, hasEmptyTypeDealer, selectedTypeDealers]);

    const buildCleanParams = React.useCallback(
        (overrides?: {
            start_date?: string | null;
            end_date?: string | null;
            month?: string | null;
            dealer_id?: string | null;
            type_dealer?: string[] | null;
        }): Record<string, string | string[]> => {
            const currentParams = new URLSearchParams(window.location.search);
            const nextParams: Record<string, string | string[]> = {};

            for (const [key, value] of currentParams.entries()) {
                if (!isTypeDealerUrlKey(key)) {
                    nextParams[key] = value;
                }
            }

            const effectiveTypeDealers =
                overrides && overrides.type_dealer !== undefined
                    ? (overrides.type_dealer ?? [])
                    : typeDealerFilter;

            if (effectiveTypeDealers.length > 0) {
                nextParams.type_dealer = effectiveTypeDealers;
            }

            if (overrides && 'dealer_id' in overrides) {
                if (overrides.dealer_id) {
                    nextParams.dealer_id = overrides.dealer_id;
                } else {
                    delete nextParams.dealer_id;
                }
            }

            if (overrides && ('month' in overrides || 'start_date' in overrides || 'end_date' in overrides)) {
                if (overrides.month) {
                    nextParams.month = overrides.month;
                    delete nextParams.start_date;
                    delete nextParams.end_date;
                } else if (overrides.start_date && overrides.end_date) {
                    nextParams.start_date = overrides.start_date;
                    nextParams.end_date = overrides.end_date;
                    delete nextParams.month;
                } else {
                    delete nextParams.start_date;
                    delete nextParams.end_date;
                    delete nextParams.month;
                }
            }

            return nextParams;
        },
        [typeDealerFilter],
    );

    const navigateWithParams = (nextParams: Record<string, string | string[]>) => {
        router.get(dailyReportIndex.url(), nextParams, {
            preserveState: true,
            preserveScroll: true,
        });
    };

    const applyDateFilter = (params: {
        start_date?: string | null;
        end_date?: string | null;
        month?: string | null;
    }) => {
        setIsDatePickerOpen(false);
        navigateWithParams(buildCleanParams(params));
    };

    const handleSelectAllDates = () => {
        applyDateFilter({ month: 'all' });
    };

    const handleSelectPreset = (preset: 'today' | '7days' | '30days' | 'thisMonth' | 'lastMonth') => {
        const now = new Date();
        if (preset === 'today') {
            const todayStr = formatDateToYMD(now);
            applyDateFilter({ start_date: todayStr, end_date: todayStr });
        } else if (preset === '7days') {
            const d = new Date();
            d.setDate(d.getDate() - 6);
            applyDateFilter({ start_date: formatDateToYMD(d), end_date: formatDateToYMD(now) });
        } else if (preset === '30days') {
            const d = new Date();
            d.setDate(d.getDate() - 29);
            applyDateFilter({ start_date: formatDateToYMD(d), end_date: formatDateToYMD(now) });
        } else if (preset === 'thisMonth') {
            const start = new Date(now.getFullYear(), now.getMonth(), 1);
            const end = new Date(now.getFullYear(), now.getMonth() + 1, 0);
            applyDateFilter({ start_date: formatDateToYMD(start), end_date: formatDateToYMD(end) });
        } else if (preset === 'lastMonth') {
            const start = new Date(now.getFullYear(), now.getMonth() - 1, 1);
            const end = new Date(now.getFullYear(), now.getMonth(), 0);
            applyDateFilter({ start_date: formatDateToYMD(start), end_date: formatDateToYMD(end) });
        }
    };

    const handleSelectMonth = (m: string) => {
        applyDateFilter({ month: m });
    };

    const handleApplyCustomRange = () => {
        if (!customStart || !customEnd) return;
        applyDateFilter({ start_date: customStart, end_date: customEnd });
    };

    const handleDealerChange = (nextDealerId: string) => {
        navigateWithParams(buildCleanParams({ dealer_id: nextDealerId || null }));
    };

    const handleTypeDealerChange = (values: string[]) => {
        const cleaned = values.filter(Boolean);
        setTypeDealerFilter(cleaned);
        navigateWithParams(buildCleanParams({ type_dealer: cleaned }));
    };

    const displayDateLabel = React.useMemo(() => {
        if (activeRangeLabel) return activeRangeLabel;
        if (startDate && endDate) {
            return startDate === endDate
                ? formatDateShort(startDate)
                : `${formatDateShort(startDate)} - ${formatDateShort(endDate)}`;
        }
        if (activeMonth === 'all') return 'Semua Tanggal';
        if (activeMonth) return formatMonthLabel(activeMonth);
        return 'Pilih Rentang Tanggal';
    }, [activeRangeLabel, startDate, endDate, activeMonth]);

    const handleSort = (key: SortKey) => {
        if (sortKey === key) {
            setSortDir((prev) => (prev === 'asc' ? 'desc' : 'asc'));
        } else {
            setSortKey(key);
            setSortDir(key === 'star_rate' ? 'asc' : 'desc');
        }
    };

    const { belowTargetH123, belowTargetH23, belowTargetOther } = React.useMemo(() => {
        const h123List: DailyReportDealerBelowTarget[] = [];
        const h23List: DailyReportDealerBelowTarget[] = [];
        const otherList: DailyReportDealerBelowTarget[] = [];

        for (const dealer of dealersBelowTarget) {
            const normalizedType = (dealer.type_dealer ?? '').trim().toUpperCase();
            if (normalizedType === 'H123' || normalizedType === 'H1') {
                h123List.push(dealer);
            } else if (normalizedType === 'H23' || normalizedType === 'H2') {
                h23List.push(dealer);
            } else {
                otherList.push(dealer);
            }
        }

        return {
            belowTargetH123: h123List,
            belowTargetH23: h23List,
            belowTargetOther: otherList,
        };
    }, [dealersBelowTarget]);

    const filterAndSortDealers = React.useCallback(
        (items: DailyReportDealerBelowTarget[]) => {
            const query = search.trim().toLowerCase();
            const filtered = !query
                ? items
                : items.filter(
                      (d) =>
                          d.nama_dealer.toLowerCase().includes(query) ||
                          d.kode_dealer.toLowerCase().includes(query) ||
                          (d.type_dealer || '').toLowerCase().includes(query),
                  );

            const list = [...filtered];
            list.sort((a, b) => {
                const valA = a[sortKey];
                const valB = b[sortKey];

                const emptyA = valA === null || valA === undefined || valA === '';
                const emptyB = valB === null || valB === undefined || valB === '';

                if (emptyA && emptyB) {
                    return a.nama_dealer.localeCompare(b.nama_dealer);
                }
                if (emptyA) return 1;
                if (emptyB) return -1;

                if (typeof valA === 'string' && typeof valB === 'string') {
                    return sortDir === 'asc' ? valA.localeCompare(valB) : valB.localeCompare(valA);
                }

                const numA = Number(valA);
                const numB = Number(valB);

                if (numA === numB) {
                    return a.nama_dealer.localeCompare(b.nama_dealer);
                }

                return sortDir === 'asc' ? numA - numB : numB - numA;
            });

            return list;
        },
        [search, sortKey, sortDir],
    );

    const sortedH123Dealers = React.useMemo(
        () => filterAndSortDealers(belowTargetH123),
        [filterAndSortDealers, belowTargetH123],
    );
    const sortedH23Dealers = React.useMemo(
        () => filterAndSortDealers(belowTargetH23),
        [filterAndSortDealers, belowTargetH23],
    );
    const sortedOtherDealers = React.useMemo(
        () => filterAndSortDealers(belowTargetOther),
        [filterAndSortDealers, belowTargetOther],
    );

    const totalShownDealers = sortedH123Dealers.length + sortedH23Dealers.length + sortedOtherDealers.length;

    const formatDealerReportLines = (items: DailyReportDealerBelowTarget[], includeType: boolean): string => {
        if (items.length === 0) {
            return '- Tidak ada';
        }

        return items
            .map((d, idx) => {
                const typePart = includeType && d.type_dealer ? ` (${d.type_dealer})` : '';
                const ratingPart = d.star_rate !== null ? d.star_rate.toFixed(2) : '-';
                return `${idx + 1}. ${d.nama_dealer}${typePart} - ${ratingPart} (${d.jumlah_review.toLocaleString('id-ID')} review)`;
            })
            .join('\n');
    };

    const formattedReportText = React.useMemo(() => {
        const h123Rating = h123.rating_gmb !== null ? h123.rating_gmb.toFixed(2) : '-';
        const h23Rating = h23.rating_gmb !== null ? h23.rating_gmb.toFixed(2) : '-';

        const sections = [
            `Daily Report GMB (${displayDateLabel})`,
            '',
            `Rating GMB H123 : ${h123Rating}`,
            `Jumlah Review : ${h123.jumlah_review.toLocaleString('id-ID')}`,
            `Rating GMB H23 : ${h23Rating}`,
            `Jumlah Review : ${h23.jumlah_review.toLocaleString('id-ID')}`,
            `List Dealer yang belum ${targetRating.toFixed(1)} :`,
            '',
            'H123 :',
            formatDealerReportLines(belowTargetH123, false),
            '',
            'H23 :',
            formatDealerReportLines(belowTargetH23, false),
        ];

        if (belowTargetOther.length > 0) {
            sections.push('', 'Lainnya :', formatDealerReportLines(belowTargetOther, true));
        }

        return sections.join('\n');
    }, [h123, h23, belowTargetH123, belowTargetH23, belowTargetOther, displayDateLabel, targetRating]);

    const handleCopyReport = async () => {
        try {
            if (navigator.clipboard?.writeText) {
                await navigator.clipboard.writeText(formattedReportText);
            } else {
                const textarea = document.createElement('textarea');
                textarea.value = formattedReportText;
                textarea.style.position = 'fixed';
                textarea.style.opacity = '0';
                document.body.appendChild(textarea);
                textarea.select();
                document.execCommand('copy');
                document.body.removeChild(textarea);
            }
            setCopied(true);
            window.setTimeout(() => setCopied(false), 2000);
        } catch {
            setCopied(false);
        }
    };

    const handleExportCsv = () => {
        const summaryRows = [
            ['RINGKASAN DAILY REPORT', displayDateLabel],
            ['Rating GMB H123', h123.rating_gmb !== null ? h123.rating_gmb.toFixed(2) : '-'],
            ['Jumlah Review H123', h123.jumlah_review],
            ['Rating GMB H23', h23.rating_gmb !== null ? h23.rating_gmb.toFixed(2) : '-'],
            ['Jumlah Review H23', h23.jumlah_review],
            [`Jumlah Dealer Belum ${targetRating.toFixed(1)} (H123)`, belowTargetH123.length],
            [`Jumlah Dealer Belum ${targetRating.toFixed(1)} (H23)`, belowTargetH23.length],
            [`Jumlah Dealer Belum ${targetRating.toFixed(1)} (Total)`, dealersBelowTarget.length],
            [],
        ];

        const headers = [
            'NO',
            'KODE DEALER',
            'NAMA DEALER',
            'TYPE DEALER',
            'RATING GMB',
            `SELISIH KE ${targetRating.toFixed(1)}`,
            'JUMLAH REVIEW PERIODE',
            'TOTAL REVIEW ALL',
        ];

        const formatCsvRows = (items: DailyReportDealerBelowTarget[]) =>
            items.map((d, idx) =>
                [
                    idx + 1,
                    `"${d.kode_dealer}"`,
                    `"${d.nama_dealer.replace(/"/g, '""')}"`,
                    d.type_dealer ? `"${d.type_dealer.replace(/"/g, '""')}"` : '',
                    d.star_rate !== null ? d.star_rate.toFixed(2) : '-',
                    d.gap_to_target !== null ? d.gap_to_target.toFixed(2) : '-',
                    d.jumlah_review,
                    d.total_review_all,
                ].join(','),
            );

        const csvLines: string[] = [
            ...summaryRows.map((r) => r.map((cell) => `"${String(cell).replace(/"/g, '""')}"`).join(',')),
            `"LIST DEALER BELUM ${targetRating.toFixed(1)} - H123"`,
            headers.join(','),
            ...formatCsvRows(sortedH123Dealers),
            '',
            `"LIST DEALER BELUM ${targetRating.toFixed(1)} - H23"`,
            headers.join(','),
            ...formatCsvRows(sortedH23Dealers),
        ];

        if (sortedOtherDealers.length > 0) {
            csvLines.push(
                '',
                `"LIST DEALER BELUM ${targetRating.toFixed(1)} - LAINNYA"`,
                headers.join(','),
                ...formatCsvRows(sortedOtherDealers),
            );
        }

        const csvContent = '\uFEFF' + csvLines.join('\n');

        const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        const filenameRange =
            isDateRangeActive && startDate && endDate ? `${startDate}_sd_${endDate}` : activeMonth || 'all';
        a.download = `Daily_Report_${filenameRange}.csv`;
        a.click();
        URL.revokeObjectURL(url);
    };

    const renderSortArrow = (key: SortKey) => {
        if (sortKey !== key) {
            return <ArrowUpDown className="ml-1 size-3 opacity-40 inline" />;
        }
        return sortDir === 'asc' ? (
            <ArrowUp className="ml-1 size-3 text-white inline" />
        ) : (
            <ArrowDown className="ml-1 size-3 text-white inline" />
        );
    };

    const renderDealerTableSection = (
        groupLabel: string,
        tagColor: string,
        items: DailyReportDealerBelowTarget[],
        totalGroupBelowCount: number,
        emptyMessage: string,
    ) => (
        <div className="space-y-2">
            <div className="flex items-center justify-between px-4 pt-4">
                <div className="flex items-center gap-2">
                    <AntTag color={tagColor} className="m-0 font-bold text-xs px-2.5 py-0.5">
                        {groupLabel}
                    </AntTag>
                    <span className="text-xs font-semibold text-muted-foreground">
                        {items.length} Dealer
                    </span>
                </div>
            </div>

            <div className="relative overflow-x-auto border-t border-b">
                <table className="w-full text-xs border-collapse text-foreground select-text whitespace-nowrap">
                    <thead>
                        <tr className="bg-slate-900 text-white text-center font-bold tracking-wider uppercase">
                            <th className="px-3 py-2.5 text-center border-r border-slate-700/60">NO</th>
                            <th
                                onClick={() => handleSort('kode_dealer')}
                                className="px-3 py-2.5 text-center cursor-pointer hover:bg-slate-800 transition-colors border-r border-slate-700/60"
                            >
                                KODE DEALER {renderSortArrow('kode_dealer')}
                            </th>
                            <th
                                onClick={() => handleSort('nama_dealer')}
                                className="px-3 py-2.5 text-left cursor-pointer hover:bg-slate-800 transition-colors border-r border-slate-700/60 min-w-[200px]"
                            >
                                NAMA DEALER {renderSortArrow('nama_dealer')}
                            </th>
                            <th
                                onClick={() => handleSort('type_dealer')}
                                className="px-3 py-2.5 text-center cursor-pointer hover:bg-slate-800 transition-colors border-r border-slate-700/60"
                            >
                                TYPE DEALER {renderSortArrow('type_dealer')}
                            </th>
                            <th
                                onClick={() => handleSort('star_rate')}
                                className="px-3 py-2.5 text-center cursor-pointer hover:bg-slate-800 transition-colors border-r border-slate-700/60"
                            >
                                RATING GMB {renderSortArrow('star_rate')}
                            </th>
                            <th
                                onClick={() => handleSort('gap_to_target')}
                                className="px-3 py-2.5 text-center cursor-pointer hover:bg-slate-800 transition-colors border-r border-slate-700/60"
                            >
                                SELISIH KE {targetRating.toFixed(1)} {renderSortArrow('gap_to_target')}
                            </th>
                            <th
                                onClick={() => handleSort('jumlah_review')}
                                className="px-3 py-2.5 text-center cursor-pointer hover:bg-slate-800 transition-colors border-r border-slate-700/60"
                            >
                                JUMLAH REVIEW {renderSortArrow('jumlah_review')}
                            </th>
                            <th
                                onClick={() => handleSort('total_review_all')}
                                className="px-3 py-2.5 text-center cursor-pointer hover:bg-slate-800 transition-colors"
                            >
                                TOTAL REVIEW ALL {renderSortArrow('total_review_all')}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        {items.length === 0 ? (
                            <tr>
                                <td colSpan={8} className="text-center py-6 text-muted-foreground text-xs">
                                    {totalGroupBelowCount === 0
                                        ? emptyMessage
                                        : 'Tidak ada dealer yang sesuai dengan pencarian.'}
                                </td>
                            </tr>
                        ) : (
                            items.map((d, index) => {
                                const isEven = index % 2 === 1;
                                return (
                                    <tr
                                        key={d.id}
                                        className={`border-b border-border/40 transition-colors hover:bg-muted/60 ${
                                            isEven ? 'bg-muted/25' : 'bg-background'
                                        }`}
                                    >
                                        <td className="px-3 py-2 text-center font-mono text-muted-foreground border-r border-border/30">
                                            {index + 1}
                                        </td>
                                        <td className="px-3 py-2 text-center font-mono font-medium border-r border-border/30">
                                            {d.kode_dealer}
                                        </td>
                                        <td className="px-3 py-2 text-left font-semibold border-r border-border/30">
                                            {d.nama_dealer}
                                        </td>
                                        <td className="px-3 py-2 text-center border-r border-border/30">
                                            {d.type_dealer ? (
                                                <AntTag color={tagColor} className="m-0 text-[11px] font-medium">
                                                    {d.type_dealer}
                                                </AntTag>
                                            ) : (
                                                <span className="text-muted-foreground italic">-</span>
                                            )}
                                        </td>
                                        <td className="px-3 py-2 text-center font-mono font-semibold text-rose-600 dark:text-rose-400 border-r border-border/30">
                                            {d.star_rate !== null ? d.star_rate.toFixed(2) : '-'}
                                        </td>
                                        <td className="px-3 py-2 text-center font-mono text-amber-600 dark:text-amber-400 border-r border-border/30">
                                            {d.gap_to_target !== null ? `-${d.gap_to_target.toFixed(2)}` : '-'}
                                        </td>
                                        <td className="px-3 py-2 text-center font-mono font-bold border-r border-border/30">
                                            {d.jumlah_review.toLocaleString('id-ID')}
                                        </td>
                                        <td className="px-3 py-2 text-center font-mono text-muted-foreground">
                                            {d.total_review_all.toLocaleString('id-ID')}
                                        </td>
                                    </tr>
                                );
                            })
                        )}
                    </tbody>
                </table>
            </div>
        </div>
    );

    return (
        <>
            <Head title="Daily Report - Pantau" />
            <div className="flex h-full flex-1 flex-col gap-4 p-4 sm:p-6">
                {/* Header & Filters Card (no overflow-hidden so date popover can overflow) */}
                <Card className="border shadow-sm">
                    <CardHeader className="flex flex-col gap-3 pb-3 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <div className="flex items-center gap-2">
                                <ClipboardList className="size-4 text-primary" />
                                <CardTitle className="text-base font-bold tracking-tight">Daily Report</CardTitle>
                                <Badge variant="secondary" className="font-semibold text-xs">
                                    {totalFilteredDealers} Showroom
                                </Badge>
                            </div>
                            <CardDescription className="text-xs mt-0.5">
                                Ringkasan harian Rating GMB H123, H23, jumlah ulasan, dan dealer yang belum mencapai rating{' '}
                                <span className="font-semibold text-foreground">{targetRating.toFixed(1)}</span>{' '}
                                <span className="font-semibold text-foreground">({displayDateLabel})</span>
                            </CardDescription>
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            {/* Date Range Picker Popover */}
                            <div className="relative" ref={datePickerRef}>
                                <button
                                    type="button"
                                    onClick={() => setIsDatePickerOpen(!isDatePickerOpen)}
                                    className="flex items-center gap-1.5 h-8 px-2.5 rounded-md border border-input bg-background hover:bg-muted/40 text-xs font-medium shadow-2xs transition-colors cursor-pointer"
                                    title="Pilih rentang tanggal atau bulan"
                                >
                                    <Calendar className="size-3.5 text-primary" />
                                    <span className="truncate max-w-[170px] sm:max-w-[240px] text-foreground font-semibold">
                                        {displayDateLabel}
                                    </span>
                                    <ChevronDown
                                        className={`size-3 text-muted-foreground transition-transform duration-200 ${
                                            isDatePickerOpen ? 'rotate-180' : ''
                                        }`}
                                    />
                                </button>

                                {isDatePickerOpen && (
                                    <div className="absolute right-0 top-full mt-1.5 z-50 w-[320px] sm:w-[380px] rounded-xl border border-border bg-popover text-popover-foreground shadow-xl p-3.5 space-y-3">
                                        <div className="flex items-center justify-between pb-2 border-b">
                                            <div className="flex items-center gap-1.5">
                                                <Calendar className="size-4 text-primary" />
                                                <span className="font-bold text-xs">Pilih Rentang Tanggal</span>
                                            </div>
                                            <button
                                                type="button"
                                                onClick={() => setIsDatePickerOpen(false)}
                                                className="rounded p-1 hover:bg-muted text-muted-foreground hover:text-foreground cursor-pointer transition-colors"
                                            >
                                                <X className="size-3.5" />
                                            </button>
                                        </div>

                                        <div className="space-y-1.5">
                                            <span className="text-[11px] font-semibold text-muted-foreground">
                                                Pilihan Cepat:
                                            </span>
                                            <div className="grid grid-cols-2 sm:grid-cols-3 gap-1.5">
                                                <Button
                                                    type="button"
                                                    variant={activeMonth === 'all' ? 'default' : 'outline'}
                                                    size="sm"
                                                    onClick={handleSelectAllDates}
                                                    className="h-7 text-[11px] px-2 justify-start truncate cursor-pointer"
                                                >
                                                    Semua Tanggal
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() => handleSelectPreset('today')}
                                                    className="h-7 text-[11px] px-2 justify-start truncate cursor-pointer"
                                                >
                                                    Hari Ini
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() => handleSelectPreset('7days')}
                                                    className="h-7 text-[11px] px-2 justify-start truncate cursor-pointer"
                                                >
                                                    7 Hari Terakhir
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() => handleSelectPreset('30days')}
                                                    className="h-7 text-[11px] px-2 justify-start truncate cursor-pointer"
                                                >
                                                    30 Hari Terakhir
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() => handleSelectPreset('thisMonth')}
                                                    className="h-7 text-[11px] px-2 justify-start truncate cursor-pointer"
                                                >
                                                    Bulan Ini
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() => handleSelectPreset('lastMonth')}
                                                    className="h-7 text-[11px] px-2 justify-start truncate cursor-pointer"
                                                >
                                                    Bulan Lalu
                                                </Button>
                                            </div>
                                        </div>

                                        <div className="space-y-2 pt-2 border-t">
                                            <span className="text-[11px] font-semibold text-muted-foreground">
                                                Kustom Rentang Tanggal:
                                            </span>
                                            <div className="grid grid-cols-2 gap-2">
                                                <div className="space-y-1">
                                                    <label className="text-[10px] text-muted-foreground font-medium">
                                                        Dari Tanggal
                                                    </label>
                                                    <input
                                                        type="date"
                                                        value={customStart}
                                                        onChange={(e) => setCustomStart(e.target.value)}
                                                        className="w-full h-8 text-xs rounded-md border border-input bg-background px-2 text-foreground focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring"
                                                    />
                                                </div>
                                                <div className="space-y-1">
                                                    <label className="text-[10px] text-muted-foreground font-medium">
                                                        Sampai Tanggal
                                                    </label>
                                                    <input
                                                        type="date"
                                                        value={customEnd}
                                                        onChange={(e) => setCustomEnd(e.target.value)}
                                                        className="w-full h-8 text-xs rounded-md border border-input bg-background px-2 text-foreground focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring"
                                                    />
                                                </div>
                                            </div>
                                            <Button
                                                type="button"
                                                size="sm"
                                                onClick={handleApplyCustomRange}
                                                disabled={!customStart || !customEnd}
                                                className="w-full h-8 text-xs font-semibold cursor-pointer"
                                            >
                                                Terapkan Rentang Tanggal
                                            </Button>
                                        </div>

                                        {availableMonths.length > 0 && (
                                            <div className="space-y-1 pt-2 border-t">
                                                <span className="text-[11px] font-semibold text-muted-foreground">
                                                    Pilih Bulan Spesifik:
                                                </span>
                                                <select
                                                    value={
                                                        !isDateRangeActive && activeMonth && activeMonth !== 'all'
                                                            ? activeMonth
                                                            : ''
                                                    }
                                                    onChange={(e) => {
                                                        if (e.target.value) {
                                                            handleSelectMonth(e.target.value);
                                                        }
                                                    }}
                                                    className="w-full h-8 text-xs rounded-md border border-input bg-background px-2 text-foreground cursor-pointer focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-ring"
                                                >
                                                    <option value="" disabled>
                                                        -- Pilih Bulan --
                                                    </option>
                                                    {availableMonths.map((m) => (
                                                        <option key={m} value={m}>
                                                            {formatMonthLabel(m)}
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>
                                        )}
                                    </div>
                                )}
                            </div>

                            {/* Dealer Filter */}
                            {isGlobal && dealersList.length > 0 && (
                                <AntSelect
                                    showSearch
                                    allowClear
                                    value={selectedDealerId || undefined}
                                    onChange={(val) => handleDealerChange(val ?? '')}
                                    placeholder={`Semua Dealer (${dealersList.length})`}
                                    className="w-48 sm:w-64"
                                    optionFilterProp="label"
                                    popupMatchSelectWidth={false}
                                    aria-label="Filter Dealer"
                                    options={[
                                        { value: '', label: `Semua Dealer (${dealersList.length})` },
                                        ...dealersList.map((d) => ({
                                            value: String(d.id),
                                            label: `${d.kode_dealer} - ${d.nama_dealer}`,
                                        })),
                                    ]}
                                />
                            )}

                            {/* Type Dealer Filter */}
                            <TypeDealerFilterSelect
                                value={typeDealerFilter}
                                options={typeDealerOptions}
                                onChange={handleTypeDealerChange}
                            />

                            {/* Copy & Export Actions */}
                            <AntButton
                                type={copied ? 'primary' : 'default'}
                                icon={copied ? <Check className="size-3.5" /> : <Copy className="size-3.5" />}
                                onClick={handleCopyReport}
                                title="Salin teks Daily Report"
                            >
                                <span>{copied ? 'Tersalin' : 'Salin Laporan'}</span>
                            </AntButton>

                            <AntButton
                                icon={<Download className="size-3.5" />}
                                onClick={handleExportCsv}
                                title="Download CSV Daily Report"
                            >
                                <span className="hidden md:inline">Export CSV</span>
                            </AntButton>
                        </div>
                    </CardHeader>
                </Card>

                {/* Summary Metrics Cards */}
                <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                    {/* H123 Card */}
                    <Card className="border shadow-sm">
                        <CardHeader className="pb-2">
                            <div className="flex items-center justify-between">
                                <CardDescription className="text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                                    Rating GMB H123
                                </CardDescription>
                                <AntTag color="blue" className="m-0 font-semibold">
                                    H123 ({h123.dealer_count} Dealer)
                                </AntTag>
                            </div>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            <div className="flex items-baseline gap-2">
                                <Star className="size-5 text-amber-500 fill-amber-500 shrink-0 self-center" />
                                <span className="text-3xl font-bold tracking-tight">
                                    {h123.rating_gmb !== null ? h123.rating_gmb.toFixed(2) : '-'}
                                </span>
                                <span className="text-xs text-muted-foreground">/ 5.00</span>
                            </div>
                            <div className="flex items-center justify-between border-t pt-2.5 text-xs">
                                <span className="inline-flex items-center gap-1.5 text-muted-foreground">
                                    <MessageSquareText className="size-3.5 text-primary" />
                                    <span>Jumlah Review</span>
                                </span>
                                <span className="font-mono text-sm font-bold text-foreground">
                                    {h123.jumlah_review.toLocaleString('id-ID')}
                                </span>
                            </div>
                            <div className="flex items-center justify-between text-[11px] text-muted-foreground">
                                <span>Total Review Keseluruhan</span>
                                <span className="font-mono font-medium">
                                    {h123.total_review_all.toLocaleString('id-ID')}
                                </span>
                            </div>
                        </CardContent>
                    </Card>

                    {/* H23 Card */}
                    <Card className="border shadow-sm">
                        <CardHeader className="pb-2">
                            <div className="flex items-center justify-between">
                                <CardDescription className="text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                                    Rating GMB H23
                                </CardDescription>
                                <AntTag color="cyan" className="m-0 font-semibold">
                                    H23 ({h23.dealer_count} Dealer)
                                </AntTag>
                            </div>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            <div className="flex items-baseline gap-2">
                                <Star className="size-5 text-amber-500 fill-amber-500 shrink-0 self-center" />
                                <span className="text-3xl font-bold tracking-tight">
                                    {h23.rating_gmb !== null ? h23.rating_gmb.toFixed(2) : '-'}
                                </span>
                                <span className="text-xs text-muted-foreground">/ 5.00</span>
                            </div>
                            <div className="flex items-center justify-between border-t pt-2.5 text-xs">
                                <span className="inline-flex items-center gap-1.5 text-muted-foreground">
                                    <MessageSquareText className="size-3.5 text-primary" />
                                    <span>Jumlah Review</span>
                                </span>
                                <span className="font-mono text-sm font-bold text-foreground">
                                    {h23.jumlah_review.toLocaleString('id-ID')}
                                </span>
                            </div>
                            <div className="flex items-center justify-between text-[11px] text-muted-foreground">
                                <span>Total Review Keseluruhan</span>
                                <span className="font-mono font-medium">
                                    {h23.total_review_all.toLocaleString('id-ID')}
                                </span>
                            </div>
                        </CardContent>
                    </Card>

                    {/* Below 4.8 Card */}
                    <Card className="border shadow-sm">
                        <CardHeader className="pb-2">
                            <div className="flex items-center justify-between">
                                <CardDescription className="text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                                    Dealer Belum {targetRating.toFixed(1)}
                                </CardDescription>
                                <AntTag
                                    color={dealersBelowTarget.length > 0 ? 'red' : 'green'}
                                    className="m-0 font-semibold"
                                >
                                    Target &ge; {targetRating.toFixed(1)}
                                </AntTag>
                            </div>
                        </CardHeader>
                        <CardContent className="space-y-3">
                            <div className="flex items-baseline gap-2">
                                {dealersBelowTarget.length > 0 ? (
                                    <AlertTriangle className="size-5 text-rose-500 shrink-0 self-center" />
                                ) : (
                                    <CheckCircle2 className="size-5 text-emerald-500 shrink-0 self-center" />
                                )}
                                <span className="text-3xl font-bold tracking-tight">{dealersBelowTarget.length}</span>
                                <span className="text-xs text-muted-foreground">
                                    dari {totalFilteredDealers} showroom
                                </span>
                            </div>
                            <div className="flex items-center justify-between border-t pt-2.5 text-xs">
                                <span className="text-muted-foreground">H123 Belum {targetRating.toFixed(1)}</span>
                                <span className="font-mono font-bold text-foreground">
                                    {h123.below_target_count} dealer
                                </span>
                            </div>
                            <div className="flex items-center justify-between text-[11px] text-muted-foreground">
                                <span>H23 Belum {targetRating.toFixed(1)}</span>
                                <span className="font-mono font-medium">{h23.below_target_count} dealer</span>
                            </div>
                        </CardContent>
                    </Card>
                </div>

                {/* Formatted Report Preview Card (Ready to Copy) */}
                <Card className="border shadow-sm">
                    <CardHeader className="flex flex-col gap-2 pb-3 border-b sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <CardTitle className="text-sm font-bold tracking-tight">
                                Format Daily Report (Siap Salin)
                            </CardTitle>
                            <CardDescription className="text-xs">
                                Format ringkasan siap kirim ke WhatsApp atau laporan harian sesuai filter aktif.
                            </CardDescription>
                        </div>
                        <Button
                            type="button"
                            size="sm"
                            variant={copied ? 'default' : 'outline'}
                            onClick={handleCopyReport}
                            className="h-8 gap-1.5 text-xs cursor-pointer self-start sm:self-auto"
                        >
                            {copied ? <Check className="size-3.5" /> : <Copy className="size-3.5" />}
                            <span>{copied ? 'Tersalin' : 'Salin Laporan'}</span>
                        </Button>
                    </CardHeader>
                    <CardContent className="pt-4 space-y-4">
                        <div className="rounded-lg border bg-muted/30 p-4 font-mono text-xs leading-relaxed text-foreground whitespace-pre-wrap select-all">
                            <div className="font-bold text-foreground mb-2">
                                Daily Report GMB ({displayDateLabel})
                            </div>
                            <div>
                                Rating GMB H123 :{' '}
                                <span className="font-bold">
                                    {h123.rating_gmb !== null ? h123.rating_gmb.toFixed(2) : '-'}
                                </span>
                            </div>
                            <div>
                                Jumlah Review :{' '}
                                <span className="font-bold">{h123.jumlah_review.toLocaleString('id-ID')}</span>
                            </div>
                            <div>
                                Rating GMB H23 :{' '}
                                <span className="font-bold">
                                    {h23.rating_gmb !== null ? h23.rating_gmb.toFixed(2) : '-'}
                                </span>
                            </div>
                            <div>
                                Jumlah Review :{' '}
                                <span className="font-bold">{h23.jumlah_review.toLocaleString('id-ID')}</span>
                            </div>
                            <div className="mt-1 font-semibold">
                                List Dealer yang belum {targetRating.toFixed(1)} :
                            </div>
                            <div className="mt-2 font-bold">H123 :</div>
                            {belowTargetH123.length === 0 ? (
                                <div className="text-emerald-600 dark:text-emerald-400">- Tidak ada</div>
                            ) : (
                                <div className="space-y-0.5 mt-0.5">
                                    {belowTargetH123.map((d, idx) => (
                                        <div key={d.id}>
                                            {idx + 1}. {d.nama_dealer} -{' '}
                                            <span className="font-semibold text-rose-600 dark:text-rose-400">
                                                {d.star_rate !== null ? d.star_rate.toFixed(2) : '-'}
                                            </span>{' '}
                                            ({d.jumlah_review.toLocaleString('id-ID')} review)
                                        </div>
                                    ))}
                                </div>
                            )}
                            <div className="mt-2 font-bold">H23 :</div>
                            {belowTargetH23.length === 0 ? (
                                <div className="text-emerald-600 dark:text-emerald-400">- Tidak ada</div>
                            ) : (
                                <div className="space-y-0.5 mt-0.5">
                                    {belowTargetH23.map((d, idx) => (
                                        <div key={d.id}>
                                            {idx + 1}. {d.nama_dealer} -{' '}
                                            <span className="font-semibold text-rose-600 dark:text-rose-400">
                                                {d.star_rate !== null ? d.star_rate.toFixed(2) : '-'}
                                            </span>{' '}
                                            ({d.jumlah_review.toLocaleString('id-ID')} review)
                                        </div>
                                    ))}
                                </div>
                            )}
                            {belowTargetOther.length > 0 && (
                                <>
                                    <div className="mt-2 font-bold">Lainnya :</div>
                                    <div className="space-y-0.5 mt-0.5">
                                        {belowTargetOther.map((d, idx) => (
                                            <div key={d.id}>
                                                {idx + 1}. {d.nama_dealer}
                                                {d.type_dealer ? ` (${d.type_dealer})` : ''} -{' '}
                                                <span className="font-semibold text-rose-600 dark:text-rose-400">
                                                    {d.star_rate !== null ? d.star_rate.toFixed(2) : '-'}
                                                </span>{' '}
                                                ({d.jumlah_review.toLocaleString('id-ID')} review)
                                            </div>
                                        ))}
                                    </div>
                                </>
                            )}
                        </div>
                    </CardContent>
                </Card>

                {/* Detailed Tables of Dealers Below 4.8 (Split by H123 & H23) */}
                <Card className="flex flex-col border shadow-sm">
                    <CardHeader className="flex flex-col gap-3 pb-3 border-b sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <div className="flex items-center gap-2">
                                <CardTitle className="text-sm font-bold tracking-tight">
                                    List Dealer yang Belum {targetRating.toFixed(1)}
                                </CardTitle>
                                <Badge variant="secondary" className="text-xs font-semibold">
                                    {totalShownDealers} Dealer
                                </Badge>
                            </div>
                            <CardDescription className="text-xs mt-0.5">
                                Daftar showroom dengan Rating GMB di bawah {targetRating.toFixed(1)} dipisah antara H123
                                dan H23 pada periode {displayDateLabel}.
                            </CardDescription>
                        </div>

                        <AntInput
                            placeholder="Cari dealer..."
                            value={search}
                            prefix={<Search className="size-3.5 text-muted-foreground" />}
                            onChange={(e) => setSearch(e.target.value)}
                            allowClear
                            className="w-full sm:w-56"
                        />
                    </CardHeader>

                    <CardContent className="p-0 flex-1 space-y-4 pb-4">
                        {renderDealerTableSection(
                            'H123',
                            'blue',
                            sortedH123Dealers,
                            belowTargetH123.length,
                            `Semua dealer H123 pada filter aktif sudah mencapai rating >= ${targetRating.toFixed(1)}.`,
                        )}
                        {renderDealerTableSection(
                            'H23',
                            'cyan',
                            sortedH23Dealers,
                            belowTargetH23.length,
                            `Semua dealer H23 pada filter aktif sudah mencapai rating >= ${targetRating.toFixed(1)}.`,
                        )}
                        {belowTargetOther.length > 0 &&
                            renderDealerTableSection(
                                'Lainnya',
                                'default',
                                sortedOtherDealers,
                                belowTargetOther.length,
                                `Tidak ada dealer lainnya yang berada di bawah rating ${targetRating.toFixed(1)}.`,
                            )}
                    </CardContent>
                </Card>
            </div>
        </>
    );
}

DailyReportPage.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard GBP',
            href: dashboard(),
        },
        {
            title: 'Daily Report',
            href: dailyReportRoute.index(),
        },
    ],
};
