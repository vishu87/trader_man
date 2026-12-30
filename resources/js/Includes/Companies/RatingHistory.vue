<script setup>
import { computed } from 'vue';

// Technical rating over time: a small line graph, one dot per saved review (hover a dot for the date and rating).
const props = defineProps({
    series: { type: Array, default: () => [] },   // [{ date: 'YYYY-MM-DD HH:MM', rating: 7.4 }] oldest first
});

const W = 560, H = 170, L = 30, R = 12, T = 12, B = 26;
const y = (v) => T + (1 - v / 10) * (H - T - B);

const pts = computed(() => {
    const s = props.series;
    if (!s.length) return [];
    const t = s.map(p => new Date(p.date.replace(' ', 'T')).getTime());
    const lo = Math.min(...t), hi = Math.max(...t);
    return s.map((p, i) => ({
        ...p,
        x: s.length === 1 ? (L + W - R) / 2 : L + ((hi === lo ? i / (s.length - 1) : (t[i] - lo) / (hi - lo)) * (W - L - R)),
        y: y(p.rating),
    }));
});
const line = computed(() => pts.value.map(p => `${p.x.toFixed(1)},${p.y.toFixed(1)}`).join(' '));
const tone = (v) => v >= 7 ? '#1a7f4b' : v >= 5 ? '#b7791f' : '#b42318';
const short = (d) => { const x = new Date(d.replace(' ', 'T')); return x.toLocaleDateString('en-IN', { day: '2-digit', month: 'short' }); };
</script>

<template>
    <div v-if="!series.length" class="text-muted" style="font-size:12.5px">No technical reviews yet — the graph fills in as reviews are saved.</div>
    <svg v-else :viewBox="`0 0 ${W} ${H}`" class="rating-graph" role="img" aria-label="Technical rating history">
        <rect :x="L" :y="y(10)" :width="W - L - R" :height="y(7) - y(10)" fill="#1a7f4b" opacity=".06" />
        <rect :x="L" :y="y(5)" :width="W - L - R" :height="y(0) - y(5)" fill="#b42318" opacity=".05" />
        <g v-for="g in [0, 2.5, 5, 7.5, 10]" :key="g">
            <line :x1="L" :x2="W - R" :y1="y(g)" :y2="y(g)" stroke="#e1e6ee" stroke-width="1" />
            <text :x="L - 5" :y="y(g) + 3" text-anchor="end" font-size="9" fill="#8591a3">{{ g }}</text>
        </g>
        <polyline v-if="pts.length > 1" :points="line" fill="none" stroke="#0e7c7b" stroke-width="2" stroke-linejoin="round" />
        <g v-for="p in pts" :key="p.id">
            <circle :cx="p.x" :cy="p.y" r="4.5" :fill="tone(p.rating)" stroke="#fff" stroke-width="1.5"><title>{{ p.date.slice(0, 16) }} — {{ p.rating.toFixed(1) }}</title></circle>
            <text :x="p.x" :y="p.y - 8" text-anchor="middle" font-size="9" fill="#44505f">{{ p.rating.toFixed(1) }}</text>
        </g>
        <text :x="pts[0].x" :y="H - 8" :text-anchor="pts.length > 1 ? 'start' : 'middle'" font-size="9" fill="#8591a3">{{ short(pts[0].date) }}</text>
        <text v-if="pts.length > 1" :x="pts[pts.length - 1].x" :y="H - 8" text-anchor="end" font-size="9" fill="#8591a3">{{ short(pts[pts.length - 1].date) }}</text>
    </svg>
</template>
