<script setup>
import DBService from '@/Service/Utils/DBService.js';

// The weekly AI technical review switch for a company (companies.ai_track). Put it in any row that has the company id:
//   <TrackToggle :com-id="row.com_id" v-model="row.ai_track" />
const props = defineProps({
    comId:      { type: [Number, String], required: true },
    modelValue: { type: [Number, Boolean], default: 0 },
    label:      { type: Boolean, default: false },   // show the word next to the icon
});
const emit = defineEmits(['update:modelValue']);

function toggle(e) {
    e.preventDefault();
    e.stopPropagation();
    const next = props.modelValue ? 0 : 1;
    emit('update:modelValue', next);   // optimistic
    DBService.postData('/api/companies/track', { com_id: props.comId, track: next }).then((data) => {
        if (!data.success) { emit('update:modelValue', next ? 0 : 1); alert(data.message); }
    });
}
</script>

<template>
    <button class="tbl-icon-btn track-toggle" :class="{ 'track-on': !!modelValue, 'track-wide': label }" :title="modelValue ? 'AI tracking ON — a technical review runs every week. Click to stop.' : 'AI tracking OFF — click to include in the weekly AI technical review'" @click="toggle">
        <i class="bi" :class="modelValue ? 'bi-eye-fill' : 'bi-eye'"></i><span v-if="label" class="ms-1">{{ modelValue ? 'Tracking' : 'Track' }}</span>
    </button>
</template>
