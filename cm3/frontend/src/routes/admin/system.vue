<template>
    <v-tabs-items :value="subTabIx" touchless>
        <v-tab-item value="ErrorLog">
            <simpleList apiPath="System/ErrorLog" context_code="S" :AddHeaders="listAddHeaders"
                :RemoveHeaders="listRemoveHeaders" :isEditingItem="bEdit || bPrint" :actions="listActions"
                @view="viewErrorLog" />

            <v-dialog v-model="eView" fullscreen scrollable hide-overlay>
                <v-card>
                    <v-card-title class="pa-0">
                        <v-toolbar dark flat color="primary">
                            <v-btn icon dark @click="eView = false">
                                <v-icon>mdi-close</v-icon>
                            </v-btn>
                            <v-toolbar-title>View Error Log Entry</v-toolbar-title>
                            <v-spacer></v-spacer>
                            <v-toolbar-items>
                                <v-btn color="primary" dark>
                                    <v-icon>mdi-export</v-icon>
                                </v-btn>
                            </v-toolbar-items>
                        </v-toolbar>
                    </v-card-title>
                    <v-card-text class="pa-0">
                        <v-container fluid>
                            <v-row>
                                <v-col cols="2" sm="2" md="2">
                                    <v-text-field label="Log ID" v-model="eSelected.id">
                                    </v-text-field>
                                </v-col>
                                <v-col cols="2" sm="2" md="2">
                                    <v-text-field label="Timestamp" v-model="eSelected.timestamp">
                                    </v-text-field>
                                </v-col>
                                <v-col cols="2" sm="2" md="2">
                                    <v-text-field label="Level" v-model="eSelected.level">
                                    </v-text-field>
                                </v-col>
                                <v-col cols="2" sm="2" md="2">
                                    <v-text-field label="Channel" v-model="eSelected.channel">
                                    </v-text-field>
                                </v-col>
                                <v-col cols="2" sm="2" md="2">
                                    <v-text-field label="Contact Name" v-model="eSelected.contact_id">
                                    </v-text-field>
                                </v-col>
                                <v-col cols="2" sm="2" md="2">
                                    <v-text-field label="IP" v-model="eSelected.remote_addr">
                                    </v-text-field>
                                </v-col>
                            </v-row>
                            <v-row>
                                <v-col cols="6" sm="12" md="6">
                                    <v-text-field label="Path" v-model="eSelected.request_uri">
                                    </v-text-field>
                                </v-col>
                                <v-col cols="6" sm="12" md="6">
                                    <v-textarea label="Message" v-model="eSelected.message" auto-grow dense rows="1">
                                    </v-textarea>
                                </v-col>
                            </v-row>
                        </v-container>
                        <h3>Data</h3>
                        <JsonEditorVue :key="eSelected.id" v-model="eSelected.dataJSON" readOnly />
                    </v-card-text>
                </v-card>
            </v-dialog>
        </v-tab-item>
        <v-tab-item value="BanList">
            <simpleList apiPath="Banlist" :AddHeaders="blAddHeaders" :actions="blActions"
                :footerActions="blFooterActions" :isEditingItem="blDialog" @edit="editBan" @create="createBan" />

            <v-dialog v-model="blDialog" persistent>

                <v-card>
                    <v-card-title class="headline">Edit Ban</v-card-title>
                    <v-card-text>
                        <banForm v-model="blSelected" />
                    </v-card-text>
                    <v-card-actions>
                        <v-spacer></v-spacer>
                        <v-btn color="default" @click="blDialog = false">Cancel</v-btn>
                        <v-btn color="primary" @click="saveBan">Save</v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>
        </v-tab-item>
        <v-tab-item value="Groups">
            <orderableList apiPath="Group" :AddHeaders="gAddHeaders" :footerActions="blFooterActions" :isEditingItem="gEdit" :actions="gActions"
                @create="createGroup" @edit="editGroup">
                <template v-slot:[`item.menu_icon`]="{ item }">
                    <v-icon size="60">mdi-{{ item.menu_icon }}</v-icon>
                </template>
                <template v-slot:[`item.active`]="{ item }">
                    <cell-toggle v-model="item.active" @input="gSetActive(item.id, $event)"></cell-toggle>
                </template>
            </orderableList>
            <v-dialog v-model="gDialog" persistent scrollable>

                <v-card>
                    <v-card-title class="headline">Edit App Group</v-card-title>
                    <v-card-text>
                        <editAppGroup v-model="gSelected" @valid="gValid = $event"/>
                    </v-card-text>
                    <v-card-actions>
                        <v-spacer></v-spacer>
                        <v-btn color="default" @click="gDialog = false">Cancel</v-btn>
                        <v-btn color="primary" @click="saveGroup" :disabled="!gValid">Save</v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>
        </v-tab-item>
        <v-tab-item value="Events">
            <simpleList apiPath="System/EventInfo" :AddHeaders="vAddHeaders" :footerActions="blFooterActions" :isEditingItem="vEdit" :actions="vActions"
                @create="createEvent" @edit="editEvent">
                <template v-slot:[`item.menu_icon`]="{ item }">
                    <v-icon size="60">mdi-{{ item.menu_icon }}</v-icon>
                </template>
                <template v-slot:[`item.active`]="{ item }">
                    <cell-toggle v-model="item.active" @input="vSetActive(item.id, $event)"></cell-toggle>
                </template>
            </simpleList>
            <v-dialog v-model="vDialog" persistent scrollable>

                <v-card>
                    <v-card-title class="headline">Edit Event</v-card-title>
                    <v-card-text>
                        <editEventInfo v-model="vSelected" @valid="vValid = $event"/>
                    </v-card-text>
                    <v-card-actions>
                        <v-spacer></v-spacer>
                        <v-btn color="default" @click="vDialog = false">Cancel</v-btn>
                        <v-btn color="primary" @click="saveEvent" :disabled="!vValid">Save</v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>
        </v-tab-item>
        <v-tab-item value="Oauth">
            <simpleList apiPath="AdminOAuthApp" :headerKey="oHeaderKey" :AddHeaders="oAddHeaders" :footerActions="blFooterActions" :isEditingItem="oEdit" :actions="oActions"
                @create="createOauth" @edit="editOauth">
                <template v-slot:[`item.active`]="{ item }">
                    <cell-toggle v-model="item.active" @input="oSetActive(item.client_id, $event)"></cell-toggle>
                </template>
            </simpleList>
            <v-dialog v-model="oDialog" persistent scrollable>

                <v-card>
                    <v-card-title class="headline">Edit Oauth</v-card-title>
                    <v-card-text>
                        <editAdminOauthApp v-model="oSelected"/>
                    </v-card-text>
                    <v-card-actions>
                        <v-spacer></v-spacer>
                        <v-btn color="default" @click="oDialog = false">Cancel</v-btn>
                        <v-btn color="primary" @click="saveOauth" >Save</v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>
        </v-tab-item>
        <v-tab-item value="Webhooks">
            <webhook-instance-manager />
        </v-tab-item>
        <v-tab-item value="Webhook Logs">
            <webhook-log-view  asEventAdmin/>
        </v-tab-item>

        <v-dialog v-model="loading" width="200" height="200" close-delay="1200" content-class="elevation-0" persistent>
            <v-card-text class="text-center overflow-hidden">
                <v-progress-circular :size="150" class="mb-0" indeterminate />
            </v-card-text>
        </v-dialog>
    </v-tabs-items>
    <!-- <v-container fluid
             fill-height>

    <v-row>
        <v-col align-self="start">
        </v-col>
    </v-row>
</v-container> -->
</template>
<script>
import {
    mapActions
} from 'vuex';
import admin from '../../api/admin';
import {
    debounce
} from '@/plugins/debounce';
import { subTabEditorByQueryIdMixin } from '@/plugins/subTabEditorByQueryId.js';
import badgeSearchList from '@/components/badgeSearchList.vue';
import simpleList from '@/components/simpleList.vue';
import orderableList from '@/components/orderableList.vue';
import banForm from '@/components/banForm.vue';
import formQuestionEditList from '@/components/formQuestionEditList.vue';
import editBadgeAdmin from '@/components/editBadgeAdmin.vue';
import cellToggle from '@/components/datagridcell/toggleValue.vue';
import editAppGroup from '@/components/editAppGroup.vue';
import editEventInfo from '@/components/editEventInfo.vue';
import editAdminOauthApp from '@/components/editAdminOauthApp.vue';
import webhookInstanceManager from '@/components/webhook/WebhookInstanceManager.vue';
import webhookLogView from '@/components/webhook/WebhookLogView.vue';

export default {
    components: {
        //badgeSearchList,
        simpleList,
        orderableList,
        banForm,
        //editBadgeAdmin,
        editAppGroup,
        editEventInfo,
        editAdminOauthApp,
        cellToggle,
        webhookInstanceManager,
        webhookLogView
    },
    mixins: [subTabEditorByQueryIdMixin],
    props: [
        'subTabIx'
    ],
    data: () => ({
        subTabs:[{
                key: 'ErrorLog',
                text: 'Error Log',
                title: 'Error Log',
                editor: {
                    editObject: 'eSelected',
                    editFunction: 'viewErrorLog',
                    dialogToggle: 'eView'
                }
            },{
                key: 'BanList',
                text: 'Banlist',
                title: 'Ban List',
                editor: {
                    editObject: 'blSelected',
                    editFunction: 'editBan',
                    dialogToggle: 'blDialog'
                }
            },{
                key: 'Groups',
                text: 'App Groups',
                title: 'Application Groups',
                editor: {
                    editObject: 'gSelected',
                    editFunction: 'editGroup',
                    dialogToggle: 'gEdit'
                }
            },{
                key: 'Events',
                text: 'Events',
                title: 'Events',
                editor: {
                    editObject: 'vSelected',
                    editFunction: 'editEvent',
                    dialogToggle: 'vEdit'
                }
            },{
                key: 'Oauth',
                text: 'Oauth',
                title: 'Oauth',
                editor: {
                    editObject: 'oSelected',
                    editFunction: 'editOauth',
                    dialogToggle: 'oEdit'
                }
            },{
                key: 'Webhooks',
                text: 'Webhooks',
                title: 'Webhook Instances'
            },{
                key: 'Webhook Logs',
                text: 'Webhook Logs',
                title: 'Webhook Logs'
            }
        ],
        listRemoveHeaders: [
            'time_checked_in'
        ],
        listAddHeaders: [{
            text: 'User',
            value: 'real_name'
        }, {
            text: 'IP',
            value: 'remote_addr'
        }, {
            text: 'URL',
            value: 'request_uri'
        }, {
            text: 'Message',
            value: 'message'
        }],
        eSelected: {},
        eView: false,
        bSelected: {},
        bEdit: false,
        bModified: false,
        bSaved: false,
        bSavedDetails: {},
        bPrint: false,
        blAddHeaders: [{
            text: 'Real Name',
            value: 'real_name'
        }, {
            text: 'Phone Number',
            value: 'phone_number'
        }, {
            text: 'Email Address',
            value: 'email_address'
        }],
        blSelected: {},
        blDialog: false,

        gAddHeaders: [{
            text: 'Name',
            value: 'name'
        }, {
            text: 'Context Code',
            value: 'context_code'
        }, {
            text: 'Menu Icon',
            value: 'menu_icon'
        }, {
            text: 'Active',
            value: 'active'
        }],
        gActions:[{
            name: 'edit',
            text: 'Edit',
            icon: 'edit-pencil'
        }],
        gSelected: {},
        gDialog:false,
        gEdit:false,
        gValid:true,

        vAddHeaders: [{
            text: 'Name',
            value: 'display_name'
        }, {
            text: 'Short Code',
            value: 'shortcode'
        }, {
            text: 'Start',
            value: 'date_start'
        }, {
            text: 'End',
            value: 'date_end'
        }, {
            text: 'Active',
            value: 'active'
        }],
        vActions:[{
            name: 'edit',
            text: 'Edit',
            icon: 'edit-pencil'
        }],
        vSelected: {},
        vDialog:false,
        vEdit:false,
        vValid:true,

        oHeaderKey:{
            text: 'Client ID',
            align: 'start',
            value: 'client_id',
        },
        oAddHeaders: [{
            text: 'App Name',
            value: 'app_name'
        }, {
            text: 'Developer Name',
            value: 'developer_name'
        }, {
            text: 'Active',
            value: 'active'
        }],
        oActions:[{
            name: 'edit',
            text: 'Edit',
            icon: 'edit-pencil'
        }],
        oSelected: {},
        oDialog:false,
        oEdit:false,

        loading: false,
        createError: '',
    }),
    computed: {
        listActions: function() {
            var result = [];
            //TODO: Detect permissions
            result.push({
                name: "view",
                text: "View"
            });
            return result;
        },
        blActions: function() {
            var result = [];
            result.push({
                name: 'edit',
                text: 'Edit',
                icon: 'edit-pencil'
            });
            return result;
        },
        blFooterActions: function() {
            var result = [];
            result.push({
                name: 'create',
                text: 'Add',
                icon: 'plus'
            });
            return result;
        },
        isCreateError: {
            get() {
                return this.createError.length > 0;
            },
            set(newval) {
                this.createError = newval ? "???" : "";
            }
        },
    },
    methods: {
        checkPermission: () => {
            console.log('Hey! Listen!');
        },
        viewErrorLog: function(errorRow) {
            console.log('view error selected from grid', errorRow);
            this.loading = true;
            admin.genericGet('System/ErrorLog/' + errorRow.id, null, (logData) => {
                logData.dataJSON = JSON.parse(logData.data);
                this.eSelected = logData;
                this.loading = false;
                this.eView = true;

            }, function() {
                this.loading = false;
            })
        },
        editBadge: function(selectedBadge) {
            console.log('edit badge selected from grid', selectedBadge);
            this.loading = true;
            admin.genericGet('Staff/Badge/' + selectedBadge.id, null, (editBadge) => {
                this.bSelected = editBadge;
                this.loading = false;
                this.bEdit = true;
                this.$nextTick(() => {
                    this.bModified = false;
                })

            }, () => {
                this.loading = false;
            })
        },
        saveBadge: function(sendStatus) {
            console.log('saving badge', this.bSelected);
            this.loading = true;
            admin.genericPost('Staff/Badge/' + this.bSelected.id + "?sendupdate=" + (sendStatus ? "true" : "false"), this.bSelected, (SavedDetails) => {
                this.bSelected = {};
                this.loading = false;
                this.bEdit = false;
                this.bSaved = true;
                this.bSavedDetails = SavedDetails;
                this.$nextTick(() => {
                    this.bModified = false;
                })

            }, () => {
                this.loading = false;
            })
        },
        createBan: function() {
            this.blDialog = true;
            this.blSelected = {};
        },
        editBan: function(selectedBan) {
            this.loading = true;
            admin.genericGet('Banlist/' + selectedBan.id, null, (editBl) => {

                this.blSelected = editBl;
                this.blDialog = true;
                this.loading = false;
            }, () => {
                this.loading = false;
            })
        },
        saveBan: function() {
            var url = 'Banlist';
            if (this.blSelected.id != undefined)
                url = url + '/' + this.blSelected.id;
            console.log("Saving ban", this.blSelected)
            admin.genericPost(url, this.blSelected, (editBt) => {

                this.blSelected = editBt;
                this.loading = false;
                this.blDialog = false;
            }, () => {
                this.loading = false;
            })
        },
        createGroup: function() {
            this.gDialog = true;
            this.gSelected = {};
            this.gValid = false;
        },
        editGroup: function(selectedGroup) {
            this.loading = true;
            admin.genericGet('Group/' + selectedGroup.id, null, (editG) => {

                this.gSelected = editG;
                this.gDialog = true;
                this.gEdit = true;
                this.gValid = true;
                this.loading = false;
            }, () => {
                this.loading = false;
            })
        },
        saveGroup: function() {
            var url = 'Group';
            if (this.gSelected.id != undefined)
                url = url + '/' + this.gSelected.id;
            console.log("Saving group", JSON.parse(JSON.stringify(this.gSelected)))
            this.loading = false;
            admin.genericPost(url, this.gSelected, () => {

                this.loading = false;
                this.gDialog = false;
                this.gEdit = false;
            }, () => {
                this.loading = false;
            })
        },
        gSetActive: function(id,active) {
            this.gEdit = true;
            var url = 'Group/' + id;
            console.log("Saving group active state", id,active)
            admin.genericPost(url, {active}, () => {
                this.gEdit = false;
            }, function() {
                
            })
        },

        
        createEvent: function() {
            this.vDialog = true;
            this.vEdit = true;
            this.vSelected = {};
            this.vValid = false;
        },
        editEvent: function(selectedEvent) {
            this.loading = true;
            admin.genericGet('System/EventInfo/' + selectedEvent.id, null, (editG) => {

                this.vSelected = editG;
                this.vDialog = true;
                this.vEdit = true;
                this.vValid = true;
                this.loading = false;
            }, () => {
                this.loading = false;
            })
        },
        saveEvent: function() {
            var url = 'System/EventInfo';
            if (this.vSelected.id != undefined)
                url = url + '/' + this.vSelected.id;
            console.log("Saving Event", JSON.parse(JSON.stringify(this.vSelected)))
            this.loading = false;
            admin.genericPost(url, this.vSelected, () => {

                this.loading = false;
                this.vDialog = false;
                this.vEdit = false;
            }, () => {
                this.loading = false;
            })
        },
        vSetActive: function(id,active) {
            this.vEdit = true;
            var url = 'System/EventInfo/' + id;
            console.log("Saving Event active state", id,active)
            admin.genericPost(url, {active}, () => {
                this.vEdit = false;
            }, () => {
                
            })
        },
        
        createOauth: function() {
            this.oDialog = true;
            this.oEdit = true;
            this.oSelected = {};
        },
        editOauth: function(selectedOauth) {
            this.loading = true;
            admin.genericGet('AdminOAuthApp/' + selectedOauth.client_id, null, (editG) => {

                this.oSelected = editG;
                this.oDialog = true;
                this.oEdit = true;
                this.loading = false;
            }, () => {
                this.loading = false;
            })
        },
        saveOauth: function() {
            var url = 'AdminOAuthApp';
            if (this.oSelected.client_id != undefined)
                url = url + '/' + this.oSelected.client_id;
            console.log("Saving Oauth", JSON.parse(JSON.stringify(this.oSelected)))
            this.loading = false;
            admin.genericPost(url, this.oSelected, () => {

                this.loading = false;
                this.oDialog = false;
                this.oEdit = false;
            }, () => {
                this.loading = false;
            })
        },
        oSetActive: function (id, active) {
            this.oEdit = true;
            var url = 'AdminOAuthApp/' + id;
            console.log("Saving AdminOAuthApp active state", id, active)
            admin.genericPost(url, { active }, () => {
                this.oEdit = false;
            }, () => {

            })
        },
    },
    watch: {
        $route() {
            this.$nextTick(this.checkPermission);
        },
        bSelected(newBadgeData) {
            this.bModified = true;
        },
    },
    created() {
        this.checkPermission();
        //this.doSearch();
        this.$emit('updateSubTabs', this.subTabs);
    }
};
</script>
