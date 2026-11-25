<template>
    <div class="webhook-log-view">
        <!-- Filter bar -->

        <!-- Log table -->
        <simpleList :apiPath="apiPath" :apiAddParams="listApiParams" :isEditingItem="logView" :AddHeaders="addHeaders"
            :actions="logActions" :search="filterSearch" @view="viewLog" @har="downloadHarData" @resend="resendLog">
            <template v-slot:top="{doSearch}">
                <v-container fluid>
                    <v-row dense>
                        <v-col cols="12" md="2" v-if="!contextFilter">
                            <v-select v-model="filterContext" :items="['A', 'S', 'B', 'E', 'G', 'M']" label="Context"
                                outlined dense clearable hide-details />
                        </v-col>
                        <v-col cols="12" md="2" v-if="!instanceFilter">
                            <v-select v-model="filterInstance" :items="instances" item-text="name" item-value="id"
                                label="Instance" outlined dense clearable hide-details />
                        </v-col>
                        <v-col cols="12" md="2" v-if="!templateFilter">
                            <v-text-field v-model="filterTemplate" label="Template" outlined dense clearable
                                hide-details />
                        </v-col>
                        <v-col cols="12" md="2">
                            <v-select v-model="filterStatus" :items="statusItems" label="Status" outlined dense
                                clearable hide-details />
                        </v-col>
                        <v-col cols="12" md="3">
                            <v-menu ref="menu" v-model="dateMenu" :close-on-content-click="false"
                                transition="scale-transition" offset-y min-width="auto">
                                <template v-slot:activator="{ on, attrs }">
                                    <v-text-field v-model="dateLabel" label="Date Range" prepend-icon="mdi-calendar"
                                        readonly outlined dense clearable hide-details @click:clear="clearDateRange"
                                        v-bind="attrs" v-on="on" />
                                </template>
                                <v-date-picker v-model="dateRange" range ok
                                    @change="dateRange && dateRange.length === 2 && (dateLabel = dateRange.join(' to '))" />
                            </v-menu>
                        </v-col>
                        <v-col cols="1">
                            <v-btn @click="doSearch">
                                <v-icon dark>
                                    mdi-refresh
                                </v-icon></v-btn>
                        </v-col>
                    </v-row>
                </v-container>
            </template>
            <template v-slot:[`item.id`]="{ item }">
                {{ item.id }}
            </template>
            <template v-slot:[`item.instance_name`]="{ item }">
                {{ item.instance_name }}
            </template>
            <template v-slot:[`item.template_name`]="{ item }">
                <v-tooltip bottom v-if="item.template_name">
                    <template v-slot:activator="{ on, attrs }">
                        <span v-bind="attrs" v-on="on">{{ item.template_name }}</span>
                    </template>
                    {{ item.template_name }}
                </v-tooltip>
            </template>
            <template v-slot:[`item.context_code`]="{ item }">
                <v-chip small :color="contextColor(item.context_code)" dark>
                    {{ item.context_code }}
                </v-chip>
            </template>
            <template v-slot:[`item.success`]="{ item }">
                <v-tooltip bottom>
                    <template v-slot:activator="{ on, attrs }">
                        <v-chip small v-bind="attrs" v-on="on"
                            :color="item.pending ? 'amber' : (item.success ? 'green' : 'red')" dark>
                            {{ item.pending ? 'Pending' : (item.success ? 'Success' : 'Failed') }}
                        </v-chip>
                    </template>
                    {{ statusTooltip(item) }}
                </v-tooltip>
            </template>
            <template v-slot:[`item.attempt`]="{ item }">
                {{ item.attempt }}/{{ item.max_attempts }}
            </template>
            <template v-slot:[`item.date_created`]="{ item }">
                {{ formatDate(item.date_created) }}
            </template>
        </simpleList>

        <!-- Log detail dialog -->
        <v-dialog v-model="logView" fullscreen scrollable hide-overlay width="900">
            <v-card>
                <v-card-title class="pa-0">
                    <v-toolbar dark flat color="primary">
                        <v-btn icon dark @click="logView = false">
                            <v-icon>mdi-close</v-icon>
                        </v-btn>
                        <v-toolbar-title>Webhook Log Entry #{{ logSelected?.id }}</v-toolbar-title>
                        <v-spacer></v-spacer>
                        <v-toolbar-items>
                            <v-btn v-if="parsedRequestData?._raw" color="secondary" dark @click="downloadRawData"
                                class="mr-2">
                                <v-icon left>mdi-get-app</v-icon>
                                Download Raw
                            </v-btn>
                            <v-btn color="secondary" dark @click="downloadHarData" class="mr-2">
                                <v-icon left>mdi-cloud-download</v-icon>
                                Download HAR
                            </v-btn>
                            <v-btn color="primary" dark @click="resendLog">
                                <v-icon left>mdi-refresh</v-icon>
                                Re-send
                            </v-btn>
                        </v-toolbar-items>
                    </v-toolbar>
                </v-card-title>
                <v-card-text class="pa-3">
                    <v-row dense>
                        <v-col cols="6">
                            <v-text-field label="Instance" v-model="logSelected.instance_name" readonly />
                        </v-col>
                        <v-col cols="6">
                            <v-text-field label="Template" v-model="logSelected.template_name" readonly />
                        </v-col>
                        <v-col cols="4">
                            <v-text-field label="Context" v-model="logSelected.context_code" readonly />
                        </v-col>
                        <v-col cols="4">
                            <v-text-field label="Event Type" v-model="logSelected.event_type" readonly />
                        </v-col>
                        <v-col cols="4">
                            <v-text-field label="Status" v-model="logSelected.response_status" readonly />
                        </v-col>
                        <v-col cols="4">
                            <v-text-field label="Attempts" v-model="logSelected.attempt" readonly
                                :suffix="'/ ' + logSelected.max_attempts" />
                        </v-col>
                        <v-col cols="8">
                            <v-text-field label="URL" v-model="logSelected.request_url" readonly />
                        </v-col>
                        <v-col cols="4">
                            <v-text-field label="Method" v-model="logSelected.request_method" readonly />
                        </v-col>
                        <v-col cols="12" v-if="logSelected.error">
                            <v-alert type="error" dense>{{ logSelected.error }}</v-alert>
                        </v-col>
                    </v-row>

                    <v-divider class="my-4" />
                    <h3>Request Headers</h3>
                    <JsonEditorVue :key="`hdr-${logSelected.id}`" v-model="parsedRequestHeaders" class="log-json-editor"
                        readOnly :mode="isJsonObject(parsedRequestHeaders) ? 'tree' : 'text'"
                        :main-menu-bar="isJsonObject(parsedRequestHeaders)" />

                    <h3 class="mt-4">Compiled Body
                        <v-tooltip bottom v-if="parsedRequestBody && parsedRequestBody !== parsedRequestData">
                            <template v-slot:activator="{ on, attrs }">
                                <v-icon v-bind="attrs" v-on="on" small class="ml-2">mdi-information</v-icon>
                            </template>
                            This is the body after template compilation and trigger processing.
                        </v-tooltip>
                    </h3>
                    <!-- Content-type-aware body viewer -->
                    <template v-if="isJsonObject(parsedRequestBody)">
                        <JsonEditorVue :key="`body-${logSelected.id}`" v-model="parsedRequestBody"
                            class="log-json-editor" readOnly :mode="isJsonObject(parsedRequestBody) ? 'tree' : 'text'"
                            :main-menu-bar="isJsonObject(parsedRequestBody)" />
                    </template>
                    <template v-else-if="requestContentType === 'text/html'">
                        <div class="body-toggle-bar mb-2">
                            <v-btn-toggle v-model="bodyRenderMode" mandatory dense>
                                <v-btn value="rendered" small @click="bodyRenderMode = 'rendered'">
                                    <v-icon left small>mdi-eye</v-icon>Rendered
                                </v-btn>
                                <v-btn value="raw" small @click="bodyRenderMode = 'raw'">
                                    <v-icon left small>mdi-code-braces</v-icon>Raw Source
                                </v-btn>
                            </v-btn-toggle>
                        </div>
                        <template v-if="bodyRenderMode === 'rendered'">
                            <iframe sandbox="" :srcdoc="rawRequestBody" class="raw-log-viewer html-viewer" />
                        </template>
                        <pre v-else class="raw-log-viewer">{{ rawRequestBody }}</pre>
                    </template>
                    <template v-else-if="requestContentType !== null">
                        <!-- Known non-JSON content type but not parseable as JSON object -->
                        <pre class="raw-log-viewer">{{ rawRequestBody }}</pre>
                    </template>
                    <template v-else>
                        <!-- Unknown content-type (legacy logs) — show in pre to avoid false "Invalid JSON" banner -->
                        <pre class="raw-log-viewer">{{ rawRequestBody }}</pre>
                    </template>


                    <h3 class="mt-4">Response Body</h3>
                    <!-- Content-type-aware response viewer -->
                    <template v-if="isJsonObject(parsedResponseBody)">
                        <JsonEditorVue :key="`resp-${logSelected.id}`" v-model="parsedResponseBody"
                            class="log-json-editor" readOnly :mode="isJsonObject(parsedResponseBody) ? 'tree' : 'text'"
                            :main-menu-bar="isJsonObject(parsedResponseBody)" />
                    </template>
                    <template v-else-if="responseContentType === 'text/html'">
                        <div class="body-toggle-bar mb-2">
                            <v-btn-toggle v-model="responseRenderMode" mandatory dense>
                                <v-btn value="rendered" small @click="responseRenderMode = 'rendered'">
                                    <v-icon left small>mdi-eye</v-icon>Rendered
                                </v-btn>
                                <v-btn value="raw" small @click="responseRenderMode = 'raw'">
                                    <v-icon left small>mdi-code-braces</v-icon>Raw Source
                                </v-btn>
                            </v-btn-toggle>
                        </div>
                        <template v-if="responseRenderMode === 'rendered'">
                            <iframe sandbox="" :srcdoc="rawResponseBody" class="raw-log-viewer html-viewer" />
                        </template>
                        <pre v-else class="raw-log-viewer">{{ rawResponseBody }}</pre>
                    </template>
                    <template v-else-if="responseContentType !== null">
                        <!-- Known non-JSON content type but not parseable as JSON object -->
                        <pre class="raw-log-viewer">{{ rawResponseBody || '(empty)' }}</pre>
                    </template>
                    <template v-else>
                        <!-- Unknown content-type (legacy logs) — show in pre to avoid false "Invalid JSON" banner -->
                        <pre class="raw-log-viewer">{{ rawResponseBody || '(empty)' }}</pre>
                    </template>

                    <h3 class="mt-4">Delivery Meta
                        <v-tooltip bottom>
                            <template v-slot:activator="{ on, attrs }">
                                <v-icon v-bind="attrs" v-on="on" small class="ml-2">mdi-information</v-icon>
                            </template>
                            Timing and delivery metadata captured during HTTP request.
                        </v-tooltip>
                    </h3>
                    <JsonEditorVue :key="`meta-${logSelected.id}`" v-model="parsedMeta" class="log-json-editor" readOnly
                        :mode="isJsonObject(parsedMeta) ? 'tree' : 'text'" :main-menu-bar="isJsonObject(parsedMeta)" />

                    <h3 class="mt-4">Request Data
                        <v-tooltip bottom>
                            <template v-slot:activator="{ on, attrs }">
                                <v-icon v-bind="attrs" v-on="on" small class="ml-2">mdi-information</v-icon>
                            </template>
                            This is the raw notification payload (before template compilation).
                            <div v-if="parsedRequestData?._truncated">Note, data is truncated!</div>
                        </v-tooltip>
                    </h3>
                    <JsonEditorVue :key="`data-${logSelected.id}`" v-model="parsedRequestData" class="log-json-editor"
                        readOnly :mode="isJsonObject(parsedRequestData) ? 'tree' : 'text'"
                        :main-menu-bar="isJsonObject(parsedRequestData)" />
                </v-card-text>
            </v-card>
        </v-dialog>

        <!-- Snackbar for resend feedback -->
        <v-snackbar v-model="snackbar.show" :color="snackbar.color" top right :timeout="5000">
            {{ snackbar.text }}
            <template v-slot:actions>
                <v-btn text @click="snackbar.show = false">Close</v-btn>
            </template>
        </v-snackbar>
    </div>
</template>

<script>
import simpleList from '@/components/simpleList.vue';
import admin from '@/api/admin';

export default {
    components: { simpleList },
    props: {
        contextFilter: { type: String, default: null },
        instanceFilter: { type: [Number, null], default: null },
        templateFilter: { type: String, default: null },
        readOnly: { type: Boolean, default: false },
        asEventAdmin: { type: Boolean, default: false }
    },
    computed: {
        apiPath() {
            return this.asEventAdmin ? 'Webhook/Log' : admin.contextToPrefix(this.contextFilter) + '/Webhook/Log/' + this.instanceFilter + '/' + this.templateFilter;
        },
        listApiParams() {
            // Push filter state into simpleList's apiAddParams so the API receives them.
            const params = {};
            if (this.filterContext) params.context_code = this.filterContext;
            if (this.filterInstance) params.instance_id = this.filterInstance;
            if (this.filterTemplate) params.template_name = this.filterTemplate;
            if (this.filterStatus !== null) params.success = this.filterStatus;
            if (this.dateRange && this.dateRange.length === 2) {
                params.dateRangeStart = this.dateRange[0];
                params.dateRangeEnd = this.dateRange[1];
            }
            return params;
        },
        addHeaders() {
            return [
                { text: 'Context', value: 'context_code' },
                { text: 'Template', value: 'template_name' },
                { text: 'Instance', value: 'instance_name' },
                { text: 'Status', value: 'success' },
                { text: 'Attempts', value: 'attempt' },
                { text: 'Date Created', value: 'date_created' }
            ];
        },
        logActions() {
            if (this.readOnly) return [];
            return [
                { name: 'resend', text: 'Re-send', icon: 'refresh' },
                { name: 'view', text: 'View', icon: 'magnify' },
                { name: 'har', text: 'HAR', icon: 'cloud-download' }
            ];
        },
        statusItems() {
            return [
                { text: 'Success', value: '1' },
                { text: 'Failed', value: '0' },
                { text: 'Pending', value: 'pending' }
            ];
        },
    },
    data() {
        return {
            filterSearch: "",
            logSelected: {},
            logView: false,
            filterContext: this.contextFilter || null,
            filterInstance: this.instanceFilter || null,
            filterTemplate: this.templateFilter || null,
            filterStatus: null,
            dateRange: null,
            dateMenu: false,
            dateLabel: '',
            instances: [],
            parsedRequestHeaders: null,
            parsedRequestBody: null,
            parsedRequestData: null,
            parsedResponseBody: null,
            parsedMeta: null,
            rawRequestBody: '',
            rawResponseBody: '',
            requestContentType: null,
            responseContentType: null,
            bodyRenderMode: 'rendered',
            responseRenderMode: 'rendered',
            snackbar: { show: false, text: '', color: '' }
        };
    },
    methods: {
        triggerSearchRefresh() {
            let v = this.filterSearch;
            this.filterSearch = v + "?"
            this.$nextTick(() => {
                this.filterSearch = v;
            });
        },
        formatDate(val) {
            if (!val) return '';
            const d = new Date(val);
            return d.toLocaleString();
        },
        contextColor(code) {
            const colors = { A: 'blue', S: 'green', B: 'orange', E: 'purple', G: 'teal', M: 'indigo' };
            return colors[code] || 'grey';
        },
        statusTooltip(item) {
            if (item.pending) {
                // Show queued dispatch time from retry_after.
                const retryAfter = item.retry_after;
                if (retryAfter) {
                    try {
                        const d = new Date(retryAfter);
                        const now = new Date();
                        const diffMs = d.getTime() - now.getTime();
                        if (diffMs > 0) {
                            const mins = Math.ceil(diffMs / 60000);
                            const label = mins === 1 ? 'minute' : 'minutes';
                            const fmt = d.toLocaleString();
                            return `Queued for dispatch in ${mins} ${label} (${fmt})`;
                        }
                        return `Queued for dispatch (${d.toLocaleString()})`;
                    } catch {
                        return `Queued for dispatch (${retryAfter})`;
                    }
                }
                return 'Queued for dispatch';
            }
            // Success or failed — show HTTP status code and response body.
            const status = item.response_status || 0;
            const statusText = this.httpReason(status);
            let parts = [`${statusText} ${status}`];
            // Append response body if short enough.
            const body = item.response_body;
            if (body && typeof body === 'string') {
                const trimmed = body.trim();
                if (trimmed.length > 0) {
                    const maxLen = 200;
                    parts.push(trimmed.length > maxLen ? trimmed.substring(0, maxLen) + '…' : trimmed);
                }
            }
            return parts.join('\n');
        },
        httpReason(code) {
            const reasons = {
                0: 'No Response', 100: 'Continue', 101: 'Switching Protocols',
                200: 'OK', 201: 'Created', 202: 'Accepted', 204: 'No Content',
                301: 'Moved Permanently', 302: 'Found', 304: 'Not Modified',
                400: 'Bad Request', 401: 'Unauthorized', 403: 'Forbidden',
                404: 'Not Found', 405: 'Method Not Allowed', 408: 'Request Timeout',
                409: 'Conflict', 422: 'Unprocessable Entity', 429: 'Too Many Requests',
                500: 'Internal Server Error', 502: 'Bad Gateway', 503: 'Service Unavailable',
                504: 'Gateway Timeout'
            };
            return reasons[code] || (code >= 400 && code < 500 ? 'Client Error' : code >= 500 ? 'Server Error' : 'Unknown');
        },
        clearDateRange() {
            this.dateRange = null;
            this.dateLabel = '';
        },
        clearFilters() {
            this.filterContext = null;
            this.filterInstance = null;
            this.filterTemplate = null;
            this.filterStatus = null;
            this.clearDateRange();
        },
        viewLog(item) {
            // Fetch the full log entry (Search only returns summary columns).
            admin.getWebhookLogEntry(item, this.asEventAdmin, (entry) => {
                this.logSelected = { ...entry, instance_name: item.instance_name || 'Unknown' };
                this.parseLogFields(entry);
                this.logView = true;
            }, (err) => {
                console.error('Failed to fetch log entry', err);
                // Fallback: show list data if full fetch fails
                this.logSelected = { ...item };
                this.parseLogFields(item);
                this.logView = true;
            });
        },
        parseLogFields(entry) {
            // Reset render modes for each new log entry
            this.bodyRenderMode = 'rendered';
            this.responseRenderMode = 'rendered';

            try {
                this.parsedRequestHeaders = entry.request_headers ? JSON.parse(entry.request_headers) : {};
            } catch {
                this.parsedRequestHeaders = entry.request_headers || '';
            }

            // Extract request content type from headers (case-insensitive search)
            this.requestContentType = null;
            if (this.parsedRequestHeaders && typeof this.parsedRequestHeaders === 'object') {
                for (const key of Object.keys(this.parsedRequestHeaders)) {
                    if (key.toLowerCase() === 'content-type') {
                        this.requestContentType = String(this.parsedRequestHeaders[key]).split(';')[0].trim().toLowerCase();
                        break;
                    }
                }
            }

            // Store raw request body for non-JSON rendering
            this.rawRequestBody = entry.request_body || '';
            // Parse request body (try JSON, fall back to raw string)
            if (entry.request_body) {
                try {
                    this.parsedRequestBody = JSON.parse(entry.request_body);
                } catch {
                    this.parsedRequestBody = entry.request_body || '';
                }
            } else {
                this.parsedRequestBody = null;
            }

            try {
                this.parsedRequestData = entry.request_data ? JSON.parse(entry.request_data) : {};
            } catch {
                const truncated = (entry.request_data || '').substring(0, 10000);
                this.parsedRequestData = { _raw: truncated, _truncated: (entry.request_data || '').length > 10000 };
            }

            // Extract response content type from the last meta attempt entry
            this.responseContentType = null;
            if (entry.meta && typeof entry.meta === 'string') {
                try {
                    const metaArr = JSON.parse(entry.meta);
                    if (Array.isArray(metaArr) && metaArr.length > 0) {
                        const lastEntry = metaArr[metaArr.length - 1];
                        if (lastEntry && lastEntry.content_type) {
                            this.responseContentType = String(lastEntry.content_type).split(';')[0].trim().toLowerCase();
                        }
                    }
                } catch { /* meta not JSON — content type won't be available */ }
            }

            // Store raw response body for non-JSON rendering
            this.rawResponseBody = entry.response_body || '';
            // Parse response body (try JSON, fall back to raw string)
            if (entry.response_body) {
                try {
                    this.parsedResponseBody = JSON.parse(entry.response_body);
                } catch {
                    this.parsedResponseBody = entry.response_body || '';
                }
            } else {
                this.parsedResponseBody = null;
            }

            try {
                this.parsedMeta = entry.meta ? JSON.parse(entry.meta) : null;
            } catch {
                this.parsedMeta = entry.meta || '';
            }
        },
        /**
         * Check if a value is an object (including arrays).
         * @param {*} val
         * @returns {boolean}
         */
        isJsonObject(val) {
            return val !== null && typeof val === 'object';
        },
        /**
         * Check if a content-type string represents JSON.
         * @param {string} ct
         * @returns {boolean}
         */
        isJsonContentType(ct) {
            if (!ct) return false;
            return ct.includes('application/json') || ct.includes('+json');
        },
        resizeIframe(event) {
            console.log('want to resize iframe')
            const iframe = event?.target || this.$refs.responseIframe;
            if (!iframe) return;
            requestAnimationFrame(() => {
                const doc = iframe.contentDocument;
                if (!doc || !doc.body) return;
                const contentHeight = Math.max(doc.body.scrollHeight, doc.documentElement.scrollHeight);
                if (contentHeight <= 0) return;
                const maxPx = Math.floor(window.innerHeight * 0.45);
                iframe.style.height = `${Math.min(Math.max(contentHeight + 16, 120), maxPx)}px`;
            });
            console.log('Setting iframe', iframe.style.height)
        },
        resendLog(item) {
            const id = (item && item.id) || this.logSelected?.id;
            if (!id) return;
            admin.resendWebhookLog(item, this.asEventAdmin, (res) => {
                const r = res.result || {};
                let msg = '';
                let color = 'success';
                if (r.queued) {
                    msg = `Re-send scheduled (new log #${res.new_log_id || '?'})`;
                } else if (r.error) {
                    msg = `Re-send failed: ${r.error}`;
                    color = 'error';
                } else {
                    const statusText = r.status ? `status ${r.status}` : 'no response';
                    msg = `Re-send result: ${r.success ? 'Success' : 'Failed'} — ${statusText}`;
                    if (!r.success) color = 'error';
                }
                this.showSnackbar(msg, color);
                this.$emit('refresh');
            }, (err) => {
                console.error('Resend failed', err);
                this.showSnackbar('Resend request failed: ' + (err.message || JSON.stringify(err)), 'error');
            });
        },
        showSnackbar(text, color = 'success') {
            this.snackbar = { show: true, text, color };
        },
        downloadRawData() {
            if (!this.logSelected?.id) return;
            const data = this.parsedRequestData?._raw || '';
            const blob = new Blob([data], { type: 'text/plain;charset=utf-8' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `webhook-log-${this.logSelected.id}-raw-request.txt`;
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(url);
        },
        downloadHarData(item) {
            const entry = item || this.logSelected;
            if (!entry?.id) return;
            admin.downloadWebhookHar(entry, this.asEventAdmin, (res) => {
                const blob = new Blob([res.data], { type: 'application/json' });
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                const filename = res.headers['content-disposition']?.match(/filename="([^"]+)"/)?.[1] || `webhook-log-${entry.id}.har`;
                a.download = filename;
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                URL.revokeObjectURL(url);
            }, (err) => {
                console.error('HAR download failed', err);
            });
        },
    },
    created() {
        admin.getWebhookInstances({}, (results) => {
            this.instances = results.filter(r => r.active);
        });
    }
};
</script>

<style scoped>
.gap-2 {
    gap: 8px;
}

.log-json-editor {
    display: flex;
    flex-direction: column;
    max-height: 45vh;
    /* Keeps each of the 5 stacked editors compact inside the modal */
    overflow: hidden;
}

.log-json-editor ::v-deep .jse-main {
    max-height: 45vh;
    overflow: auto;
}

.raw-log-viewer {
    max-height: 45vh;
    overflow: auto;
    white-space: pre-wrap;
    word-break: break-word;
    background: #f5f5f5;
    border: 1px solid #e0e0e0;
    border-radius: 4px;
    padding: 12px;
    margin: 0;
    font-family: monospace;
    font-size: 13px;
    line-height: 1.4;
}

.html-viewer {
    height: 45vh;
    width: 100%;
    border: 1px solid #e0e0e0;
    border-radius: 4px;
    background: #fff;
}

.body-toggle-bar {
    display: flex;
    gap: 0;
}
</style>
