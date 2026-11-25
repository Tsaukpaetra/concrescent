<template>
    <div class="webhook-instance-manager">
        <simpleList apiPath="Webhook/Instance" :isEditingItem="instanceEdit" :AddHeaders="addHeaders"
            :actions="listActions" :footerActions="footerActions" show-expand @edit="editInstance"
            @create="createInstance">
            <template v-slot:[`item.active`]="{ item }">
                <cell-toggle v-model="item.active" @input="setActive(item)"></cell-toggle>
            </template>
            <template v-slot:expanded-item="{ headers, item }">
                <td :colspan="headers.length" class="pa-0">
                    <v-container fluid class="pa-0">
                        <simpleList :apiPath="'Webhook/Template/' + item.id + ''" :isEditingItem="templateEdit"
                            show-expand :headerKey="{
                                text: 'Context Code',
                                align: 'start',
                                value: 'context_code',
                            }" :AddHeaders="tAddHeaders" :actions="listActions" :footerActions="footerActions"
                            @edit="editTemplate" @create="createTemplate" @delete="deleteTemplate">
                            <template v-slot:[`item.active`]="{ item }">
                                <cell-toggle v-model="item.active" @input="setTemplateActive(item)"></cell-toggle>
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
                <v-card-title class="headline">Edit Webhook Template - {{ item.name }}</v-card-title>
                <v-divider></v-divider>
                <v-card-text>
                    <webhook-template-form ref="templateForm" v-model="selectedTemplate" :instanceId="item.id"
                        :is-new="isNewTemplate" @valid="templateValid = $event" />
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
        </v-container>
        </td>
</template>
</simpleList>

<v-dialog v-model="instanceEdit" scrollable max-width="700">
    <v-card>
        <v-card-title class="headline">{{ isNew ? 'Add' : 'Edit' }} Webhook Instance</v-card-title>
        <v-divider></v-divider>
        <v-card-text>
            <webhook-instance-form :is-new="isNew" v-model="selectedInstance" @valid="instanceValid = $event" />
        </v-card-text>
        <v-divider></v-divider>
        <v-card-actions>
            <v-spacer></v-spacer>
            <v-btn color="default" @click="instanceEdit = false">Cancel</v-btn>
            <v-btn color="primary" @click="saveInstance" :disabled="!instanceValid">Save</v-btn>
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
    components: {
        simpleList,
        cellToggle,
        webhookTemplateForm,
        webhookInstanceForm,
        webhookLogView
    },
    emits: ['closed', 'saved'],
    data() {
        return {
            selectedInstance: {},
            instanceEdit: false,
            instanceValid: true,
            providerKeys: [],
            selectedTemplate: {},
            templateEdit: false,
            templateValid: true,
            isNewTemplate: false
        };
    },
    computed: {
        ...mapState('products', ['gotWebhookProviders']),
        isNew() {
            return !this.selectedInstance.id;
        },
        addHeaders() {
            return [
                { text: 'Name', value: 'name' },
                { text: 'Provider', value: 'provider_key' },
                { text: 'Endpoint', value: 'endpoint' },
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
        },
        tAddHeaders() {
            return [
                { text: 'Name', value: 'name' },
                { text: 'Instance', value: 'instance_name' },
                { text: 'Active', value: 'active' }
            ];
        },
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
        editInstance(item) {
            admin.getWebhookInstance(item.id, (result) => {
                this.selectedInstance = { ...result };
                this.instanceEdit = true;
            }, (err) => {
                console.error('Failed to fetch full instance, using list data', err);
                this.selectedInstance = { ...item };
                this.instanceEdit = true;
            });
        },
        createInstance() {
            this.instanceEdit = true;
            this.instanceValid = false;
            this.selectedInstance = { method: 'POST', max_retries: 3, retry_backoff_ms: 1000, active: true };
        },
        saveInstance() {
            const isNew = !this.selectedInstance.id;
            admin.saveWebhookInstance(this.selectedInstance, isNew, (result) => {
                const saved = result || { ...this.selectedInstance };
                this.instanceEdit = false;
                // Emit the saved instance so the parent can select it
                this.$emit('saved', saved);
                // Close the manager dialog and refresh
                this.$emit('closed');
            }, (err) => {
                console.error('Save failed', err);
            });
        },
        setActive(item) {
            const url = 'Webhook/Instance/' + item.id;
            admin.genericPut(url, { active: item.active }, () => { }, () => { });
        },
        editTemplate(item) {
            this.isNewTemplate = false;
            this.templateEdit = true;
            // Capture provider_key from list item (API joins instance data)
            const savedProviderKey = item.provider_key;
            admin.getWebhookTemplate(item.context_code, item.instance_id, item.name, true, (result) => {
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
                isNew,true,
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
                this.selectedTemplate,true,
                () => {
                    this.templateEdit = false;
                    this.selectedTemplate = {};
                },
                (err) => { console.error('Delete failed', err); }
            );
        },
        setTemplateActive(item) {
            admin.saveWebhookTemplate(item.context_code, {instance_id: item.instance_id, name: item.name, active: item.active }, false, true, () => { }, () => { });
        },

    }
};
</script>
