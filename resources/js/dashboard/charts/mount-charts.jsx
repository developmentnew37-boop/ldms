import { Component } from 'react';
import { createRoot } from 'react-dom/client';
import DeliveryTrend from './delivery-trend.jsx';
import DeliveryOutcomes from './delivery-outcomes.jsx';

class ChartErrorBoundary extends Component {
    state = { failed: false };

    static getDerivedStateFromError() {
        return { failed: true };
    }

    componentDidCatch() {
        this.props.onError();
    }

    render() {
        return this.state.failed ? null : this.props.children;
    }
}

export function mountCharts(trendElement, outcomesElement, initialData, onError) {
    const trendRoot = createRoot(trendElement);
    const outcomesRoot = createRoot(outcomesElement);
    const motionQuery = window.matchMedia('(prefers-reduced-motion: reduce)');
    let data = initialData;
    let destroyed = false;

    function render() {
        if (destroyed) {
            return;
        }

        const reducedMotion = motionQuery.matches;
        trendRoot.render(<ChartErrorBoundary onError={onError}><DeliveryTrend daily={data.daily} reducedMotion={reducedMotion} /></ChartErrorBoundary>);
        outcomesRoot.render(<ChartErrorBoundary onError={onError}><DeliveryOutcomes outcomes={data.outcomes} total={data.total} reducedMotion={reducedMotion} /></ChartErrorBoundary>);
    }

    motionQuery.addEventListener('change', render);
    render();

    return {
        update(nextData) {
            data = nextData;
            render();
        },
        destroy() {
            destroyed = true;
            motionQuery.removeEventListener('change', render);
            trendRoot.unmount();
            outcomesRoot.unmount();
        },
    };
}
