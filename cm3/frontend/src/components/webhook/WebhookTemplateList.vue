<template>
    <div class="webhook-template-list">
        <simpleList
            show-expand
            :apiPath="apiPath"
            :isEditingItem="templateEdit"
            :headerKey="{text:'Name',align:'start',value:'name'}"
            :internalKey="item => JSON.stringify(item)"
            :AddHeaders="addHeaders"
            :actions="listActions"
            :footerActions="footerActions"
            @edit="editTemplate"
            @create="createTemplate"
            @delete="deleteTemplate"
            @update:results="existingTemplates = $event"
        >
            <template v-slot:[`item.active`]="{ item }">
                <cell-toggle v-model="item.active" @input="setActive(item)"></cell-toggle>
            </template>
            <template v-slot:expanded-item="{ headers, item }">
                <td :colspan="headers.length" class="pa-1">
                    <webhook-log-view :instanceFilter="item.instance_id" :contextFilter="item.context_code"
                        :templateFilter="item.name" />
                </td>
            </template>
        </simpleList>

        <v-dialog v-model="templateEdit" scrollable max-width="800">
            <v-card>
                <v-card-title class="headline">Edit Webhook Template</v-card-title>
                <v-divider></v-divider>
                <v-card-text>
                    <webhook-template-form
                        ref="templateForm"
                        v-model="selectedTemplate"
                        :context-code="contextCode"
                        :is-new="isNewTemplate"
                        @valid="templateValid = $event"
                        @addInstance="showInstanceDialog = true"
                    />
                </v-card-text>
                <v-divider></v-divider>
                <v-card-actions>
                    <v-btn v-if="selectedTemplate.name" color="error" @click="deleteTemplate">Delete</v-btn>
                    <v-spacer></v-spacer>
                    <v-btn color="default" @click="templateEdit = false">Cancel</v-btn>
                    <v-btn color="primary" @click="saveTemplate" :disabled="!templateValid">Save</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <!-- Instance creation dialog when creating a new template -->
        <v-dialog v-model="showInstanceDialog" scrollable max-width="700">
            <v-card>
                <v-card-title class="headline">Create New Webhook Instance</v-card-title>
                <v-divider></v-divider>
                <v-card-text>
                    <webhook-instance-form
                        :is-new="true"
                        v-model="selectedInstance"
                        @valid="instanceValid = $event"
                    />
                </v-card-text>
                <v-divider></v-divider>
                <v-card-actions>
                    <v-spacer></v-spacer>
                    <v-btn color="default" @click="showInstanceDialog = false">Cancel</v-btn>
                    <v-btn color="primary" @click="saveInstance" :disabled="!instanceValid">Create</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
    </div>
</template>

<script>
import simpleList from '@/components/simpleList.vue';
import cellToggle from '@/components/datagridcell/toggleValue.vue';
import webhookTemplateForm from './WebhookTemplateForm.vue';
import webhookInstanceForm from './WebhookInstanceForm.vue';
import webhookLogView from '@/components/webhook/WebhookLogView.vue';
import admin from '@/api/admin';
import {
    mapState,
    mapActions
} from 'vuex';

export default {
    components: { simpleList, cellToggle, webhookTemplateForm, webhookInstanceForm ,
        webhookLogView},
    props: {
        instanceId: { type: String, default: '*'},
        contextCode: { type: String, default: null },
    },
    data() {
        return {
            selectedTemplate: {},
            selectedProviderKey: null,
            selectedInstance: {},
            instanceValid: true,
            templateEdit: false,
            templateValid: true,
            existingTemplates: [],
            instances: [],
            showInstanceDialog: false,
            isNewTemplate: false
        };
    },
    computed: {
        ...mapState('products', ['gotWebhookProviders']),
        apiPath(){
            //TODO: Support absent contextCode?
            return admin.contextToPrefix(this.contextCode) + '/Webhook/Template/'+this.instanceId;
        },
        addHeaders() {
            return [
                { text: 'Instance', value: 'instance_name' },
                { text: 'Provider', value: 'provider_key' },
                { text: 'Active', value: 'active' }
            ];
        },
        listActions() {
            return [
                { name: 'edit', text: 'Edit', icon: 'pencil' }
            ];
        },
        footerActions() {
            return [
                { name: 'create', text: 'Add', icon: 'plus' }
            ];
        }
    },
    created() {
        // Load providers from store if not already cached
        if (!this.gotWebhookProviders) {
            this.getWebhookProviders();
        }
    },
    methods: {
        ...mapActions('products', [
            'getWebhookProviders'
        ]),
        editTemplate(item) {
            this.isNewTemplate = false;
            this.templateEdit = true;
            // Capture provider_key from list item (API joins instance data)
            const savedProviderKey = item.provider_key;
            admin.getWebhookTemplate(item.context_code, item.instance_id, item.name, false, (result) => {
                this.selectedTemplate = { ...result };
                this.selectedProviderKey = savedProviderKey;
            }, (err) => {
                console.error('Failed to fetch full template, using list data', err);
                this.selectedTemplate = { ...item };
                this.selectedProviderKey = savedProviderKey;
            });
        },
        createTemplate() {
            this.templateEdit = true;
            this.templateValid = true;
            this.isNewTemplate = true;
            this.selectedTemplate = { context_code: this.contextCode || '' };
        },
        saveTemplate() {
            if (this.isNewTemplate && !this.selectedTemplate.instance_id) {
                // Initialize instance form with defaults before opening dialog
                this.selectedInstance = {
                    name: '',
                    provider_key: '',
                    method: 'POST',
                    max_retries: 3,
                    retry_backoff_ms: 1000,
                    active: true
                };
                this.instanceValid = true;
                this.showInstanceDialog = true;
                return;
            }
            const isNew = this.isNewTemplate;
            const data = { ...this.selectedTemplate };

            admin.saveWebhookTemplate(
                data.context_code,
                data,
                isNew,false,
                () => {
                    this.templateEdit = false;
                    this.selectedTemplate = {};
                    this.isNewTemplate = false;
                    this.selectedProviderKey = null;
                },
                (err) => { console.error('Save failed', err); }
            );
        },
        deleteTemplate() {
            if (!this.selectedTemplate.name) return;
            admin.deleteWebhookTemplate(
                this.selectedTemplate.context_code,
                this.selectedTemplate, false,
                () => {
                    this.templateEdit = false;
                    this.selectedTemplate = {};
                },
                (err) => { console.error('Delete failed', err); }
            );
        },
        setActive(item) {
            admin.saveWebhookTemplate(item.context_code, {instance_id: item.instance_id, name: item.name, active: item.active }, false, false, () => { }, () => { });
        },
        onInstanceSaved(saved) {
            // Auto-select the newly created instance in the template form
            this.selectedTemplate.instance_id = saved.id;
            this.selectedProviderKey = saved.provider_key;
            // Update the form's instance list so the instance appears in the dropdown
            if (this.$refs.templateForm) {
                this.$refs.templateForm.instanceList = this.$refs.templateForm.instanceList
                    .filter(i => i.id !== saved.id);
                this.$refs.templateForm.instanceList.push(saved);
            }
            this.showInstanceDialog = false;
            // Refresh instance list so newly created instance appears for future edits
            if (this.$store.state.products.selectedEventId) {
                admin.getWebhookInstances({ event_id: this.$store.state.products.selectedEventId }, (results) => {
                    this.instances = (results || []).filter(r => r.active);
                });
            }
        },
        saveInstance() {
            const data = { ...this.selectedInstance };
            admin.saveWebhookInstance(data, true, (result) => {
                if (!result || !result.id) {
                    console.error('Instance saved but no id returned');
                    return;
                }
                this.onInstanceSaved(result);
            }, (err) => {
                console.error('Save failed', err);
            });
        }
    }
};
</script>
