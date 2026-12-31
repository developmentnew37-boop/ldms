import { useId } from 'react';
import { Area, AreaChart, CartesianGrid, XAxis, YAxis } from 'recharts';
import { ChartContainer, ChartTooltip, ChartTooltipContent } from './ui/chart.jsx';

const config = {
    successful: { label: 'Successful', color: 'var(--chart-success)' },
    failed: { label: 'Failed', color: 'var(--chart-failed)' },
};

export default function DeliveryTrend({ daily, reducedMotion }) {
    const gradientId = useId().replace(/[^a-zA-Z0-9_-]/g, '');

    return (
        <ChartContainer config={config} aria-label="Successful and failed deliveries by day">
            <AreaChart accessibilityLayer data={daily} margin={{ top: 12, right: 12, bottom: 0, left: -20 }}>
                <defs>
                    <linearGradient id={`success-${gradientId}`} x1="0" y1="0" x2="0" y2="1">
                        <stop offset="0%" stopColor="var(--color-successful)" stopOpacity={0.22} />
                        <stop offset="100%" stopColor="var(--color-successful)" stopOpacity={0.015} />
                    </linearGradient>
                </defs>
                <CartesianGrid vertical={false} stroke="var(--chart-grid)" strokeDasharray="3 5" />
                <XAxis dataKey="label" axisLine={false} tickLine={false} tickMargin={12} minTickGap={40} tick={{ fill: 'var(--chart-muted)', fontSize: 11 }} />
                <YAxis axisLine={false} tickLine={false} tickMargin={8} tickCount={5} tick={{ fill: 'var(--chart-muted)', fontSize: 11 }} tickFormatter={(value) => value >= 1000 ? `${Number((value / 1000).toFixed(1))}k` : value} />
                <ChartTooltip cursor={{ stroke: 'var(--chart-muted)', strokeDasharray: '3 4' }} content={<ChartTooltipContent indicator="line" />} />
                <Area type="monotone" dataKey="successful" stroke="var(--color-successful)" fill={`url(#success-${gradientId})`} strokeWidth={2.5} activeDot={{ r: 4, strokeWidth: 3, stroke: 'var(--admin-surface, #fff)' }} isAnimationActive={!reducedMotion} animationDuration={650} animationEasing="ease-out" />
                <Area type="monotone" dataKey="failed" stroke="var(--color-failed)" fill="var(--color-failed)" fillOpacity={0.035} strokeWidth={1.75} activeDot={{ r: 3, strokeWidth: 2, stroke: 'var(--admin-surface, #fff)' }} isAnimationActive={!reducedMotion} animationDuration={650} animationEasing="ease-out" />
            </AreaChart>
        </ChartContainer>
    );
}
