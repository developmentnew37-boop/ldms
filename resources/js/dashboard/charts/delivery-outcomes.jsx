import { Label, Pie, PieChart } from 'recharts';
import { ChartContainer, ChartTooltip, ChartTooltipContent } from './ui/chart.jsx';

const config = {
    successful: { label: 'Successful', color: 'var(--chart-success)' },
    pending: { label: 'Pending', color: 'var(--chart-pending)' },
    failed: { label: 'Failed', color: 'var(--chart-failed)' },
};

export default function DeliveryOutcomes({ outcomes, total, reducedMotion }) {
    return (
        <ChartContainer config={config} aria-label="Delivery outcomes: successful, pending, and failed">
            <PieChart accessibilityLayer>
                <ChartTooltip content={<ChartTooltipContent hideLabel nameKey="name" />} />
                <Pie data={outcomes} dataKey="value" nameKey="name" innerRadius="73%" outerRadius="95%" paddingAngle={3} cornerRadius={5} strokeWidth={0} startAngle={90} endAngle={-270} isAnimationActive={!reducedMotion} animationDuration={750} animationEasing="ease-out">
                    <Label content={({ viewBox }) => {
                        if (!viewBox || !('cx' in viewBox)) {
                            return null;
                        }

                        return <text x={viewBox.cx} y={viewBox.cy} textAnchor="middle" dominantBaseline="middle">
                            <tspan x={viewBox.cx} y={viewBox.cy - 5} fill="var(--chart-ink)" fontSize="30" fontWeight="600" letterSpacing="-1">{total.toLocaleString('en-US')}</tspan>
                            <tspan x={viewBox.cx} y={viewBox.cy + 20} fill="var(--chart-muted)" fontSize="12">total deliveries</tspan>
                        </text>;
                    }} />
                </Pie>
            </PieChart>
        </ChartContainer>
    );
}
