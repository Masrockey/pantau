import { Head } from '@inertiajs/react';
import React from 'react';
import {
    DealerOverview as DealerOverviewComponent,
    type DealerOverviewItem,
    type DealerOverviewSummary,
} from '@/components/dashboard/dealer-overview';
import { dashboard } from '@/routes';
import dealerOverviewRoute from '@/routes/dealer-overview';

interface DealerOverviewPageProps {
    dealers: DealerOverviewItem[];
    summary: DealerOverviewSummary | null;
    availableMonths: string[];
    activeMonth: string | null;
    startDate?: string | null;
    endDate?: string | null;
    activeRangeLabel?: string | null;
    isDateRangeActive?: boolean;
    supportsDateRange?: boolean;
    selectedDealerId: string;
    availableTypeDealers?: string[];
    selectedTypeDealers?: string[];
    isGlobal: boolean;
    userRole: string;
}

export default function DealerOverviewPage({
    dealers = [],
    summary = null,
    availableMonths = [],
    activeMonth = null,
    startDate = null,
    endDate = null,
    activeRangeLabel = null,
    isDateRangeActive = false,
    supportsDateRange = false,
    selectedDealerId = '',
    availableTypeDealers = [],
    selectedTypeDealers = [],
}: DealerOverviewPageProps) {
    return (
        <>
            <Head title="Dealer Overview - Pantau" />
            <div className="flex h-full flex-1 flex-col gap-4 p-4 sm:p-6">
                <DealerOverviewComponent
                    dealers={dealers}
                    summary={summary}
                    availableMonths={availableMonths}
                    activeMonth={activeMonth}
                    startDate={startDate}
                    endDate={endDate}
                    activeRangeLabel={activeRangeLabel}
                    isDateRangeActive={isDateRangeActive}
                    supportsDateRange={supportsDateRange}
                    selectedDealerId={selectedDealerId}
                    availableTypeDealers={availableTypeDealers}
                    selectedTypeDealers={selectedTypeDealers}
                />
            </div>
        </>
    );
}

DealerOverviewPage.layout = {
    breadcrumbs: [
        {
            title: 'Dashboard GBP',
            href: dashboard(),
        },
        {
            title: 'Dealer Overview',
            href: dealerOverviewRoute.index(),
        },
    ],
};
