<template>
    <v-form>
        <v-container fluid>
            <v-row dense>
                <v-col :cols="contextCode == '' ? 3 : 6" v-if="!instanceId">
                    <v-select v-model="form.instance_id" :items="instanceList" item-text="name" item-value="id"
                        label="Instance" :rules="[v => !!v || 'Instance is required']" :required="isNew" outlined
                        :readonly="!isNew">
                        <template v-slot:prepend-item>
                            <v-list-item v-if="showAddInstance" ripple @mousedown.prevent @click="$emit('addInstance')">
                                <v-list-item-action>
                                    <v-icon>
                                        mdi-plus
                                    </v-icon>
                                </v-list-item-action>
                                <v-list-item-content>
                                    <v-list-item-title>
                                        Create New Provider Instance
                                    </v-list-item-title>
                                </v-list-item-content>
                            </v-list-item>
                            <v-divider class="mt-2"></v-divider>
                        </template>
                    </v-select>
                </v-col>
                <v-col cols="3" md="3" v-if="!contextCode">
                    <v-select v-model="form.context_code" :items="availableContexts" item-text="name"
                        item-value="context_code" label="Context Code" :rules="[v => !!v || 'Context is required']"
                        required outlined />
                </v-col>
                <v-col cols="12" md="6">
                    <v-combobox v-model="nameData" :items="formattedSuggestions" :return-object="false"
                        item-value="value" item-text="text" :rules="isNew ? [nameRules] : []"
                        :messages="selectedNameTip" label="Template Name" placeholder="Enter or select a template name"
                        :required="isNew" outlined :clearable="isNew" :readonly="!isNew" @input="handleName">
                        <template v-slot:item="{ item }">
                            <v-list-item-content>
                                <v-list-item-title>{{ item.text }}</v-list-item-title>
                                <v-list-item-subtitle class="text--secondary">
                                    {{ item.tip }}
                                </v-list-item-subtitle>
                            </v-list-item-content>
                        </template>
                    </v-combobox>
                </v-col>
            </v-row>
            <v-row dense>
                <v-col cols="12">
                    <v-text-field v-model="form.description" label="Description" outlined />
                </v-col>
            </v-row>
            <v-row dense>
                <v-col cols="12">
                    <label class="text-body-2 font-weight-bold">Payload Template</label>
                    <span class="text-caption">
                        <template v-if="payloadDocumentationLink">
                            <a :href="payloadDocumentationLink" target="_blank" rel="noopener" class="text-info">📖
                                Docs</a>
                            <span class="mx-1">·</span>
                        </template>
                        <template v-if="payloadWebtoolLink">
                            <a :href="payloadWebtoolLink" target="_blank" rel="noopener" class="text-info">🔧 Tool</a>
                            <span class="mx-1" v-if="payloadDocumentationLink">·</span>
                        </template>
                    </span>
                    <JsonEditorVue :key="`${form.instance_id}:${form.context_code}:${form.name}`" :content="payloadEditor" :onChange="onPayloadEditorChange"
                        :modes="['code', 'form', 'text', 'preview', 'tree']" style="min-height: 200px;" />
                </v-col>
            </v-row>
            <v-row dense>
                <v-col cols="12">
                    <v-switch v-model="form.active" label="Active" color="primary" inset />
                </v-col>
            </v-row>
        </v-container>
    </v-form>
</template>

<script>
import admin from '@/api/admin';
import { debounce } from '@/plugins/debounce.js';
import {
    mapState,
    mapGetters,
    mapActions
} from 'vuex'

// Module-level sync guard — avoids Vue 2 reserved-key lint errors for
// _-prefixed data keys while correctly tracking per-instance sync state.
const _syncingInstances = new Set();

export default {
    props: {
        value: {
            type: Object,
            default: () => ({})
        },
        contextCode: {
            type: String,
            default: null
        },
        instanceId: {
            type: [Number, null],
            default: null
        },
        isNew: {
            type: Boolean,
            default: false
        },
    },
    created() {
        // Load providers from store if not already cached
        if (!this.gotWebhookProviders) {
            this.getWebhookProviders();
        }
    },
    emits: ['valid', 'addInstance'],
    beforeCreate() {
        // Module-level set used instead of data() key to avoid
        // vue/no-reserved-keys lint errors for _-prefixed keys.
    },
    data() {
        return {
            form: {},
            nameData: null,
            instanceList: [],
            payloadEditor: { text: '' },
            autoFillEnabled: true
        };
    },
    computed: {
        ...mapState('products', ['gotWebhookProviders']),
        ...mapGetters('products', ['webhookProviders']),
        ...mapGetters('mydata', {
            'hasEventPerm': 'hasEventPerm',
            'hasGroupPerm': 'hasGroupPerm',
        }),
        availableContexts() {
            if (this.contextCode) {
                const contexts = this.$store.state.products.badgecontexts || [];
                const found = contexts.find(c => c.context_code === this.contextCode);
                return found ? [{ context_code: found.context_code, name: found.name || found.context_code }] : [];
            }
            const contexts = this.$store.state.products.badgecontexts || [];
            return contexts.map(c => ({
                context_code: c.context_code,
                name: c.name || c.context_code
            }));
        },
        suggestedNames() {
            return this.getNameTranslationForContext(this.form.context_code);
        },
        formattedSuggestions() {
            return Object.keys(this.suggestedNames).map(key => ({
                value: key,
                text: this.suggestedNames[key].text,
                tip: this.suggestedNames[key].tip
            }));
        },
        selectedNameTip() {
            if (typeof this.nameData !== 'string') return '';
            const suggestion = this.suggestedNames[this.nameData];
            return suggestion ? suggestion.tip : '';
        },
        showAddInstance() {
            return this.canManageWebhooks && this.isNew
        },
        canManageWebhooks() {
            return this.hasEventPerm(['GlobalAdmin', 'Webhook_Manage']);
        },
        nameRules() {
            return v => !!v || 'Template name is required';
        },
        providerDataResolved() {
            const key = this.computedProviderKey;
            if (!key || !this.webhookProviders) return {};
            const found = this.webhookProviders.find(p => p.key === key);
            return found || {};
        },
        payloadDocumentationLink() {
            return this.providerDataResolved.payload_documentation || null;
        },
        payloadWebtoolLink() {
            return this.providerDataResolved.payload_webtool || null;
        },
        providerDefaultPayload() {
            const def = this.providerDataResolved.default_payload_template;
            if (def === null || def === undefined) return null;
            if (typeof def === 'string') return def;
            return JSON.stringify(def, null, 2);
        },
        computedProviderKey() {
            if (this.form.instance_id) {
                const inst = this.instanceList.find(i => i.id === this.form.instance_id);
                return inst ? inst.provider_key : null;
            }
            return null;
        },
        contextForDiskLookup() {
            return this.form.context_code || this.contextCode;
        },
        availableDiskNames() {
            const providerKey = this.computedProviderKey;
            if (!providerKey) return [];
            // Find provider data with matching key
            const provider = this.webhookProviders
                ? this.webhookProviders.find(p => p.key === providerKey)
                : null;
            const templates = provider && Array.isArray(provider.templates) ? provider.templates : [];
            const ctx = this.contextForDiskLookup;
            if (!ctx) return [];
            return templates
                .filter(t => t.context_code === ctx)
                .map(t => t.name);
        },
    },
    mounted() {
        this.debouncedAutoFill = debounce(() => this.attemptAutoFill(), 300);
        if (!this.instanceId && this.$store.state.products.selectedEventId) {
            admin.getWebhookInstances({ event_id: this.$store.state.products.selectedEventId }, (results) => {
                this.instanceList = (results || []).filter(r => r.active);
            });
        }
        if (this.isNew && this.contextCode && this.form.instance_id) {
            this.attemptAutoFill();
        }
    },
    watch: {
        value: {
            deep: true,
            handler(newVal) {
                this._syncFromValue(newVal);
            },
            immediate: true
        },
        'form.instance_id'(newId) {
            // When instance_id changes (new instance created or user selects one),
            // trigger auto-fill if conditions are met.
            if (this.isNew && newId) {
                this.debouncedAutoFill();
            }
        },
        form: {
            deep: true,
            handler() {
                if (_syncingInstances.has(this)) return;
                this.emitPayload();
            }
        },
        payloadEditor: {
            deep: true,
            handler() {
                if (_syncingInstances.has(this)) return;
                this.autoFillEnabled = false;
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
         * and the module-level _syncingInstances set prevents deep watchers
         * from echoing back during sync.
         */
        _syncFromValue(newVal) {
            // Module-level set used instead of data() key to avoid
            // vue/no-reserved-keys lint errors for _-prefixed keys.

            // Clear existing form properties
            Object.keys(this.form).forEach(k => this.$delete(this.form, k));

            // Repopulate from prop
            const clone = newVal || {};
            Object.entries(clone).forEach(([k, v]) => this.$set(this.form, k, v));

            this.nameData = clone.name || null;

            // Sync payload editor: { text } for JsonEditorVue
            if (clone.payload_template != null) {
                this.payloadEditor = { text: String(clone.payload_template) };
                this._existingPayload = String(clone.payload_template);
            } else {
                this.payloadEditor = { text: '' };
                this._existingPayload = undefined;
            }

            // Preserve externally-set props that aren't in the clone
            if (this.contextCode && !this.form.context_code) {
                this.$set(this.form, 'context_code', this.contextCode);
            }
            if (this.instanceId && !this.form.instance_id) {
                this.$set(this.form, 'instance_id', this.instanceId);
            }

            this.autoFillEnabled = this.isNew;

            // Deep watchers fire for each $set above but are guarded by _syncing.
            // Clear the guard after all mutations complete.
            _syncingInstances.add(this);
            this.$nextTick(() => { _syncingInstances.delete(this); });
        },
        handleName(value) {
            const oldName = this.form.name || '';
            if (!value) {
                this.form.name = '';
                this.nameData = null;
                this.debouncedAutoFill();
            } else {
                this.form.name = value;
                this.nameData = value;
                // If the name changed, clear the editor so the disk template
                // loader for the new name can overwrite it.  We must restore
                // autoFillEnabled after the payloadEditor watcher fires but
                // before (or during) the debounced auto-fill that just fired,
                // so the content guard won't block on the subsequent run.
                if (oldName && value !== oldName) {
                    // Save whether auto-fill was enabled before the watcher fires.
                    const wasEnabled = this.autoFillEnabled;
                    // Clear first so attemptAutoFill's content guard passes.
                    this.payloadEditor = { text: '' };
                    // The payloadEditor watcher fires synchronously and sets
                    // autoFillEnabled = false.  Restore it before the debounced
                    // callback fires.  Use a short delay to match Vue's tick
                    // cycle so the watcher completes first.
                    this.debouncedAutoFill();
                    this.autoFillEnabled = wasEnabled;
                } else {
                    this.debouncedAutoFill();
                }
            }
            this.emitPayload();
        },
        emitPayload() {
            const raw = this.payloadEditor;
            let payloadTemplate = '';
            if (raw && typeof raw === 'object') {
                if (raw.text !== undefined) {
                    payloadTemplate = String(raw.text);
                } else if (raw.json !== undefined) {
                    try {
                        payloadTemplate = JSON.stringify(raw.json);
                    } catch {
                        payloadTemplate = '';
                    }
                }
            } else if (raw !== null && raw !== undefined) {
                payloadTemplate = String(raw);
            }
            const data = { ...this.form };
            data.name = this.nameData || this.form.name;
            data.payload_template = payloadTemplate;
            this.$emit('input', data);
            this.$emit('valid', !!(data.name && data.instance_id && (data.context_code || this.contextCode)));
        },
        attemptAutoFill() {
            if (!this.isNew) return;
            if (!this.autoFillEnabled) return;

            const context = this.form.context_code || this.contextCode;
            const instanceId = this.form.instance_id;
            const name = this.nameData;
            if (!context || !instanceId || !name) return;

            const editorText = this.payloadEditor && typeof this.payloadEditor === 'object' && this.payloadEditor.text
                ? this.payloadEditor.text
                : '';
            if (editorText.trim() !== '' && editorText.trim() !== '{}') return;

            const providerKey = this.computedProviderKey;
            if (!providerKey) return;

            // Guard against 404: only call API if the disk template actually exists
            if (!this.availableDiskNames.includes(name)) return;

            _syncingInstances.add(this);
            admin.getProviderDiskTemplate(providerKey, context, name, (disk) => {
                if (disk && disk.payload_template != null) {
                    this.payloadEditor = { text: String(disk.payload_template) };
                } else if (this.providerDefaultPayload) {
                    this.payloadEditor = { text: this.providerDefaultPayload };
                } else {
                    this.payloadEditor = { text: '' };
                }
                this.form.description = disk.description || ''
                _syncingInstances.delete(this);
                this.emitPayload();
            }, (err) => {
                if (this.providerDefaultPayload) {
                    this.payloadEditor = { text: this.providerDefaultPayload };
                } else {
                    this.payloadEditor = { text: '' };
                }
                _syncingInstances.delete(this);
                this.emitPayload();
            });
        },
        onPayloadEditorChange(content) {
            // Normalize to { text } form — tree/form modes emit { json }
            if (content && typeof content === 'object') {
                if (content.text !== undefined) {
                    this.payloadEditor = { text: String(content.text) };
                } else if (content.json !== undefined) {
                    try {
                        this.payloadEditor = { text: JSON.stringify(content.json) };
                    } catch {
                        this.payloadEditor = { text: '' };
                    }
                }
            }
        },
        getNameTranslationForContext(context_code) {
            if (context_code == 'A') {
                return {
                    'payment-Completed': {
                        text: 'Cart payment completed',
                        tip: 'Transaction confirmation email'
                    },
                    'payment-Incomplete': {
                        text: 'Cart payment incomplete',
                        tip: 'Transaction reminder email'
                    },
                };
            } else {
                return {
                    ...{
                        'payment-Completed': {
                            text: 'Cart payment completed',
                            tip: 'Transaction confirmation email'
                        },
                        'payment-Incomplete': {
                            text: 'Cart payment incomplete',
                            tip: 'Transaction reminder email'
                        },
                        'payment-AwaitingApproval': {
                            text: 'Cart payment awaiting approval',
                            tip: 'Sent when application submits the application and it needs to be approved to continue'
                        },
                        'application-InProgress': {
                            text: 'Application saved but not submitted',
                            tip: 'Should not happen but it\'s here just in case...'
                        },
                        'application-Submitted': {
                            text: 'Application submitted for review',
                            tip: 'Reminder for when application is still just submitted'
                        },
                        'application-Cancelled': {
                            text: 'Application Cancelled',
                            tip: 'Sent when application is cancelled'
                        },
                        'application-Rejected': {
                            text: 'Application Rejected',
                            tip: 'Sent when application is rejected'
                        },
                        'application-PendingAcceptance': {
                            text: 'Cart payment incomplete',
                            tip: 'Sent when application needs to confirm acceptance'
                        },
                        'application-Waitlisted': {
                            text: 'Application Waitlisted',
                            tip: 'Sent when application is waitlisted'
                        },
                    },
                    ...(context_code == 'S' ? {
                        'application-Onboarding': {
                            text: 'Application Onboarding',
                            tip: 'Sent when application enters onboarding phase'
                        },
                        'application-Active': {
                            text: 'Application Completed and active',
                            tip: 'Sent when application is complete and staff is Active'
                        },
                        'application-Terminated': {
                            text: 'Application Terminated',
                            tip: 'Sent when application is terminated'
                        }
                    } : {
                        'subbadge-Completed': {
                            text: 'Cart payment completed, message for sub-badges',
                            tip: 'Transaction confirmation Badge email'
                        },
                        'subbadgeapplication-Accepted': {
                            text: 'Application Completed for sub badges',
                            tip: 'Sent when sending update on an accepted application'
                        }
                    })
                }
            }
        },
    }
};
</script>
