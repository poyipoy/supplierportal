import {
    ArcElement,
    BarController,
    BarElement,
    CategoryScale,
    Chart,
    DoughnutController,
    Filler,
    Legend,
    LineController,
    LineElement,
    LinearScale,
    LogarithmicScale,
    PointElement,
    ScatterController,
    Title,
    Tooltip,
} from 'chart.js';

let registered = false;
let radarRegistered = false;

export function ensureChartJs() {
    if (!registered) {
        Chart.register(
            BarController,
            LineController,
            ScatterController,
            DoughnutController,
            BarElement,
            LineElement,
            PointElement,
            ArcElement,
            CategoryScale,
            LinearScale,
            LogarithmicScale,
            Filler,
            Legend,
            Tooltip,
            Title,
        );
        registered = true;
    }

    if (typeof window !== 'undefined') {
        const wasMissing = typeof window.Chart !== 'function';
        window.Chart = Chart;
        window.AdasiChart?.applyDefaults?.();
        if (wasMissing) {
            window.dispatchEvent(new CustomEvent('adasi:chartjs-ready'));
        }
    }

    return Chart;
}

export async function ensureRadarController() {
    ensureChartJs();
    if (radarRegistered) {
        return Chart;
    }
    const { RadarController, RadialLinearScale } = await import('chart.js');
    Chart.register(RadarController, RadialLinearScale);
    radarRegistered = true;
    return Chart;
}

export { Chart };
