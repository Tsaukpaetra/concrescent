<template>
    <v-form>
        <v-container fluid>
            <v-row dense>
                <v-col cols="12" md="6">
                    <v-text-field v-model="form.name" label="Name" :rules="[v => !!v || 'Name is required']" required />
                </v-col>
                <v-col cols="12" md="6">
                    <v-combobox v-model="form.provider_key" :items="providerKeys" label="Provider"
                        :rules="[v => !!v || 'Provider is required']" required
                        hint="Select from available providers or enter custom" persistent-hint />
                </v-col>
            </v-row>
            <v-row dense>
                <v-col cols="12">
                    <v-text-field v-model="form.endpoint" :placeholder="endpointPlaceholder" required
                        label="Endpoint URL" outlined type="url"
                        :rules="[v => !!v || 'Endpoint is required', v => isValidUrl(v) || 'Must be a valid URL (e.g. https://example.com/webhook)']" />
                </v-col>
            </v-row>
            <v-row dense>
                <v-col cols="12" md="3">
                    <v-select v-model="form.method" :items="httpMethods" label="Method" outlined />
                </v-col>
                <v-col cols="12" md="2">
                    <v-text-field v-model.number="form.max_retries" type="number" label="Max Retries" min="0"
                        outlined />
                </v-col>
                <v-col cols="12" md="4">
                    <v-text-field v-model.number="form.retry_backoff_ms" type="number" label="Retry Backoff (ms)"
                        min="0" outlined hint="Base delay for exponential backoff" />
                </v-col>
                <v-col cols="12" md="3">
                    <v-switch v-model="form.active" label="Active" color="primary" inset dense hide-details class="ma-0 pa-0"/>
                    <v-switch v-model="form.queue" label="Always Queue" color="primary" inset dense hide-details class="ma-0 pa-0"/>
                </v-col>
            </v-row>
            <v-row dense>
                <v-col cols="12">
                    <v-label>Custom Headers (JSON)</v-label>
                    <SchemaJsonEditor :key="form.id" v-model="form.headers" :schema="webhookHeadersSchema" />
                </v-col>
            </v-row>

        </v-container>
    </v-form>
</template>

<script>
import {
    mapState,
    mapGetters,
    mapActions
} from 'vuex';
import SchemaJsonEditor from '@/components/SchemaJsonEditor.vue'
import webhookHeadersSchema from '@/schemas/webhookHeaders.schema.json';
// Module-level sync guard — avoids Vue 2 reserved-key lint errors for
// _-prefixed data keys while correctly tracking per-instance sync state.
const _syncingInstances = new Set();


export default {
    components: { SchemaJsonEditor },
    props: {
        value: {
            type: Object,
            default: () => ({})
        },
        /**
         * When true, provider defaults (headers, method, endpoint) are applied
         * on initial load and on provider_key change. When false (editing an
         * existing instance), provider_key changes only reset method/endpoint
         * — existing headers are preserved.
         */
        isNew: {
            type: Boolean,
            default: false
        }
    },
    data() {
        return {
            form: {},
            httpMethods: ['POST', 'GET', 'PUT', 'PATCH'],
            webhookHeadersSchema,
        };
    },
    created() {
        // Load providers from store if not already cached
        this.getWebhookProviders();
    },
    computed: {
        ...mapGetters('products', [
            'webhookProviders'
        ]),
        providerKeys() {
            if (!this.webhookProviders || !Array.isArray(this.webhookProviders)) return [];
            return this.webhookProviders.map(p => p.key);
        },
        /**
         * Resolved provider data for the selected provider key.
         */
        selectedProviderData() {
            return this.webhookProviders.find(p => p.key === this.form.provider_key) || {
                key: this.form.provider_key,
                description: 'Custom Webhook',
                endpoint: 'https://webhook.site/{token}',
                method: 'POST',
                headers: {}
            };
        },
        /**
         * Endpoint placeholder from provider defaults, or a generic hint.
         */
        endpointPlaceholder() {
            if (this.form.endpoint) return null;
            return this.selectedProviderData.endpoint;
        },

    },
    watch: {
        value: {
            handler(newVal) {
                this._syncFormFromValue(newVal);
            },
            immediate: true
        },
        'form.provider_key'(newKey) {
            // Only populate provider defaults for new instances, or when the
            // instance has no headers yet (empty/null/missing).
            if (!newKey || !this.selectedProviderData) return;

            const headersEmpty = (() => {
                const h = this.form.headers;
                if (h == null) return true;
                if (typeof h === 'string') {
                    return h.trim() === '' || h === '{}';
                }
                if (typeof h === 'object' && !Array.isArray(h)) {
                    return Object.keys(h).length === 0;
                }
                return true;
            })();

            if (this.isNew || headersEmpty) {
                this.$set(this.form, 'headers', this.selectedProviderData.headers);
                this.$set(this.form, 'method', this.selectedProviderData.method || 'POST');
            }
        },
        form: {
            deep: true,
            handler() {
                if (_syncingInstances.has(this)) return;
                this.emitPayload();
            }
        }
    },
    methods: {
        ...mapActions('products', [
            'getWebhookProviders'
        ]),
        /**
         * Sync internal form state from the parent's value prop.
         * Uses $set/$delete so Vue 2 reactivity tracks each property,
         * and the module-level _syncingInstances set prevents the deep
         * watcher from echoing back during sync.
         */
        _syncFormFromValue(newVal) {
            // Clear existing properties
            Object.keys(this.form).forEach(k => this.$delete(this.form, k));
            // Repopulate
            const clone = newVal || {};
            Object.entries(clone).forEach(([k, v]) => {
                // Convert headers from DB string to object for the editor
                if (k === 'headers' && typeof v === 'string' && v.trim() !== '' && v !== '{}') {
                    try {
                        this.$set(this.form, k, JSON.parse(v));
                        return;
                    } catch {
                        // Invalid JSON — leave as string
                    }
                }
                this.$set(this.form, k, v);
            });
            // Deep watcher fires for each $set above but is guarded by _syncing.
            // Clear the guard after all mutations complete.
            _syncingInstances.add(this);
            this.$nextTick(() => { _syncingInstances.delete(this); });
        },
        emitPayload() {
            const data = { ...this.form };
            // Always emit headers as a JSON string for the database.
            // The form receives the wire-format string from the DB, converts
            // it to an object for the editor, and stringifies it back out.
            let headersVal = this.form.headers;
            if (headersVal != null && typeof headersVal === 'object' && !Array.isArray(headersVal)) {
                data.headers = JSON.stringify(headersVal);
            } else if (typeof headersVal === 'string') {
                data.headers = headersVal;
            } else {
                data.headers = null;
            }
            this.$emit('input', data);
            this.$emit('valid', !!this.form.name && !!this.form.provider_key && !!this.form.endpoint && this.isValidUrl(this.form.endpoint));
        },
        isValidUrl(url) {
            if (!url) return false;
            try {
                new URL(url);
                return true;
            } catch {
                return false;
            }
        },

    },
};
</script>
<style></style>