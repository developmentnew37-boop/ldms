/**
 * shadcn/ui chart primitives, adapted to JSX and the DiamondLinks theme.
 * Source: https://ui.shadcn.com/r/styles/new-york-v4/chart.json
 *
 * MIT License — Copyright (c) 2023 shadcn
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
 * THE SOFTWARE.
 */
import * as React from 'react';
import * as RechartsPrimitive from 'recharts';
import { cn } from './utils.js';

const ChartContext = React.createContext(null);

function useChart() {
    const context = React.useContext(ChartContext);

    if (!context) {
        throw new Error('useChart must be used within a ChartContainer.');
    }

    return context;
}

export function ChartContainer({ id, className, children, config, ...props }) {
    const uniqueId = React.useId();
    const chartId = `chart-${id ?? uniqueId.replace(/[^a-zA-Z0-9_-]/g, '')}`;
    const colorVariables = Object.fromEntries(Object.entries(config)
        .filter(([, item]) => item.color)
        .map(([key, item]) => [`--color-${key}`, item.color]));

    return (
        <ChartContext.Provider value={{ config }}>
            <div
                data-slot="chart"
                data-chart={chartId}
                className={cn('flex h-full w-full justify-center text-xs [&_.recharts-layer]:outline-hidden [&_.recharts-sector]:outline-hidden [&_.recharts-surface]:outline-hidden', className)}
                style={colorVariables}
                {...props}
            >
                <RechartsPrimitive.ResponsiveContainer initialDimension={{ width: 320, height: 260 }}>
                    {children}
                </RechartsPrimitive.ResponsiveContainer>
            </div>
        </ChartContext.Provider>
    );
}

export const ChartTooltip = RechartsPrimitive.Tooltip;

export function ChartTooltipContent({ active, payload, className, indicator = 'dot', hideLabel = false, hideIndicator = false, label, labelFormatter, labelClassName, formatter, color, nameKey, labelKey }) {
    const { config } = useChart();
    const tooltipLabel = React.useMemo(() => {
        if (hideLabel || !payload?.length) {
            return null;
        }

        const [item] = payload;
        const key = `${labelKey ?? item?.dataKey ?? item?.name ?? 'value'}`;
        const itemConfig = getPayloadConfigFromPayload(config, item, key);
        const value = !labelKey && typeof label === 'string' ? (config[label]?.label ?? label) : itemConfig?.label;

        if (labelFormatter) {
            return <div className={cn('font-medium', labelClassName)}>{labelFormatter(value, payload)}</div>;
        }

        return value ? <div className={cn('font-medium', labelClassName)}>{value}</div> : null;
    }, [label, labelFormatter, payload, hideLabel, labelClassName, config, labelKey]);

    if (!active || !payload?.length) {
        return null;
    }

    const nestLabel = payload.length === 1 && indicator !== 'dot';

    return (
        <div className={cn('grid min-w-40 items-start gap-2 rounded-lg border border-neutral-200 dark:border-edge bg-white dark:bg-surface px-3 py-2.5 text-xs text-neutral-950 dark:text-content shadow-lg', className)}>
            {!nestLabel ? tooltipLabel : null}
            <div className="grid gap-2">
                {payload.filter((item) => item.type !== 'none').map((item, index) => {
                    const key = `${nameKey ?? item.name ?? item.dataKey ?? 'value'}`;
                    const itemConfig = getPayloadConfigFromPayload(config, item, key);
                    const indicatorColor = color ?? item.payload?.fill ?? item.color;

                    return (
                        <div key={index} className={cn('flex w-full flex-wrap items-stretch gap-2', indicator === 'dot' && 'items-center')}>
                            {formatter && item?.value !== undefined && item.name ? formatter(item.value, item.name, item, index, item.payload) : <>
                                {itemConfig?.icon ? <itemConfig.icon /> : !hideIndicator && (
                                    <div className={cn('shrink-0 rounded-xs', indicator === 'dot' ? 'size-2.5' : 'w-1')}
                                        style={{ backgroundColor: indicatorColor }} />
                                )}
                                <div className={cn('flex flex-1 justify-between gap-6 leading-none', nestLabel ? 'items-end' : 'items-center')}>
                                    <div className="grid gap-1.5">
                                        {nestLabel ? tooltipLabel : null}
                                        <span className="text-neutral-500 dark:text-muted">{itemConfig?.label ?? item.name}</span>
                                    </div>
                                    {item.value != null && <span className="font-medium tabular-nums">{typeof item.value === 'number' ? item.value.toLocaleString('en-US') : String(item.value)}</span>}
                                </div>
                            </>}
                        </div>
                    );
                })}
            </div>
        </div>
    );
}

function getPayloadConfigFromPayload(config, payload, key) {
    if (typeof payload !== 'object' || payload === null) {
        return undefined;
    }

    const inner = typeof payload.payload === 'object' && payload.payload !== null ? payload.payload : undefined;
    let configKey = key;

    if (typeof payload[key] === 'string') {
        configKey = payload[key];
    } else if (inner && typeof inner[key] === 'string') {
        configKey = inner[key];
    }

    return configKey in config ? config[configKey] : config[key];
}
