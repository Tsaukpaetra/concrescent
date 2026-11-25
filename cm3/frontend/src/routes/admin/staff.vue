<template>
    <v-tabs-items :value="subTabIx" touchless>
        <v-tab-item value="Badges">
            <badgeSearchList apiPath="Staff/Badge" context_code="S" :AddHeaders="listAddHeaders"
                :RemoveHeaders="listRemoveHeaders" :isEditingItem="bEdit || bPrint" showExport :exportPrettifiers="exportStaffPrettifiers" :actions="listActions"
                @edit="editBadge">

                <template v-slot:[`item.__assigned_positions`]="{ item }">

                    <v-toolbar dense flat color="transparent">
                        <v-chip v-for="(pos, ix) in item.assigned_positions" :key="ix" left>{{
                            pos.department_text }}: {{ pos.position_text }}</v-chip>
                    </v-toolbar>
                </template>
                
                <template v-slot:[`item.assignments`]="{ item }">
                    <cellAssignedPositions :assignment_id="item.id" 
                    :position_ids="item.assignments_positions.split(',').filter(x => x)"
                    :onboarded="item.assignments_onboarded.split(',').filter(x => x)"
                    >{{ item.assignments }}</cellAssignedPositions>
                </template>
            </badgeSearchList>

            <v-dialog v-model="bEdit" fullscreen scrollable hide-overlay>
                <v-card>
                    <v-card-title class="pa-0">
                        <v-toolbar dark flat color="primary">
                            <v-btn icon dark @click="bEdit = false">
                                <v-icon>mdi-close</v-icon>
                            </v-btn>
                            <v-toolbar-title>Edit Badge</v-toolbar-title>
                            <v-spacer></v-spacer>
                            <v-toolbar-items>
                                <v-menu offset-y open-on-hover>
                                    <template v-slot:activator="{ on, attrs }">
                                        <v-btn :color="bModified ? 'green' : 'primary'" dark v-bind="attrs" v-on="on">
                                            <v-icon>mdi-content-save</v-icon>
                                        </v-btn>
                                    </template>
                                    <v-list>
                                        <v-list-item @click="saveBadge(true)">
                                            <v-list-item-title>
                                                Save and send status email
                                            </v-list-item-title>
                                        </v-list-item>
                                        <v-list-item @click="saveBadge(false)">
                                            <v-list-item-title>
                                                Save only
                                            </v-list-item-title>
                                        </v-list-item>
                                    </v-list>
                                </v-menu>
                            </v-toolbar-items>
                        </v-toolbar>
                    </v-card-title>
                    <v-card-text class="pa-0">
                        <editBadgeAdmin v-model="bSelected" @save="saveBadge" />
                    </v-card-text>
                </v-card>
            </v-dialog>
            <v-dialog v-model="bSaved">

                <v-card>
                    <v-card-title class="headline">Saved</v-card-title>
                    <v-card-text>
                        Successfully saved.

                    </v-card-text>
                    <v-card-actions>
                        <v-spacer></v-spacer>
                        <v-btn color="primary" @click="bSaved = false">Ok</v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>
        </v-tab-item>
        <v-tab-item value="Types">
            <orderableList apiPath="Staff/BadgeType" :AddHeaders="btAddHeaders" :actions="btActions"
                :footerActions="btFooterActions" :isEditingItem="btDialog" @edit="editBadgeType"
                @create="createBadgeType" >
                
                <template v-slot:[`item.active`]="{ item }">
                    <cell-toggle v-model="item.active" @input="sSetActive(item.id, $event)"></cell-toggle>
                </template>
            </orderableList>

            <v-dialog v-model="btDialog" scrollable>

                <v-card>
                    <v-card-title class="headline">Edit Badge Type</v-card-title>
                    <v-divider></v-divider>
                    <v-card-text>

                        <badgeTypeForm v-model="btSelected" />
                    </v-card-text>
                    <v-divider></v-divider>
                    <v-card-actions>
                        <v-spacer></v-spacer>
                        <v-btn color="default" @click="btDialog = false">Cancel</v-btn>
                        <v-btn color="primary" @click="saveBadgeType">Save</v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>
        </v-tab-item>
        <v-tab-item value="Questions">
            <formQuestionEditList context_code="S" />
        </v-tab-item>
        <v-tab-item value="Departments">
            <treeList apiPath="Staff/Department" :AddHeaders="dAddHeaders" :actions="dActions"
                :footerActions="btFooterActions" :isEditingItem="(dDialog || dMoving)" @edit="editDepartment"
                @create="createDepartment" @moveup="moveDepartmentUp" @movedown="moveDepartmentDown" />
            <v-dialog v-model="dDialog" scrollable>

                <v-card>
                    <v-card-title class="headline">Edit Department</v-card-title>
                    <v-divider></v-divider>
                    <v-card-text>

                        <editDepartment v-model="dSelected" />
                    </v-card-text>
                    <v-divider></v-divider>
                    <v-card-actions>
                        <v-spacer></v-spacer>
                        <v-btn color="default" @click="dDialog = false">Cancel</v-btn>
                        <v-btn color="primary" @click="saveDepartment">Save</v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>
        </v-tab-item>
        <v-tab-item value="Mail">

        <simpleList apiPath="Mail/Template/S"
                    :isEditingItem="eEdit"
                    :headerKey="{text:'Name',align:'start',value:'name'}"                    
                    internalKey="name"
                    :AddHeaders="eAddHeaders"
                    :actions="eActions"
                    :footerActions="btFooterActions"
                    @edit="editEmailTemplate"
                    @create="createEmailTemplate"
                    @delete="deleteEmailTemplate"
                    @update:results="eExistingTemplates = $event">

            <template v-slot:[`item.name`]="{ item }">
                <v-tooltip right>
                        <template v-slot:activator="{ on, attrs }">
                            <span v-bind="attrs" v-on="on">
                            {{  eNameTranslation[item.name]?.text ?? item.name }}</span>

                        </template>
                        {{ eNameTranslation[item.name]?.tip ?? 'Custom email' }}
                    </v-tooltip>
                </template>
                <template v-slot:[`item.active`]="{ item }">
                <cell-toggle v-model="item.active" @input="eSetActive(item.name, $event)"></cell-toggle>
            </template>
        </simpleList>
        <v-dialog v-model="eEdit"
                  scrollable>

            <v-card>
                <v-card-title class="headline">Edit Email template</v-card-title>
                <v-divider></v-divider>
                <v-card-text>
                    <EmailTemplateEditor v-model="eSelected"
                                   :suggestedNames="eNameTranslation" 
                                   :allowSetName="eIsNew" 
                                   :existingNames="eExistingTemplateNames"
                                   :templateData="bSelected"/>
                </v-card-text>
                <v-divider></v-divider>
                <v-card-actions>
                    <v-btn color="error"
                           @click="deleteEmailTemplate">Reset</v-btn>
                    <v-spacer></v-spacer>
                    <v-tooltip top>
                        <template v-slot:activator="{ on, attrs }">
                            <v-btn color="primary"
                                v-bind="attrs"
                                v-on="on"
                                @click="eloadBadgeDataDialog = true">
                                <v-icon>mdi-briefcase-upload</v-icon>
                            </v-btn>
                        </template>
                        <span>Load Preview Data</span>
                    </v-tooltip>
                    <v-spacer></v-spacer>
                    <v-btn color="default"
                           @click="eEdit = false">Cancel</v-btn>
                    <v-btn color="primary"
                           @click="saveEmailTemplate">Save</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
        <v-dialog v-model="eDelete" max-width="500" persistent>
            <v-card>
                <v-card-title class="headline"> Confirm Reset Action </v-card-title>

                <v-card-text>
                    <v-alert type="warning" prominent class="mb-4">
                        Resetting does not delete prior messages based on the selected
                        template, but will impact the re-rendering of the recorded message
                        data.
                    </v-alert>
                    Are you sure you want to proceed with the reset?
                </v-card-text>

                <v-card-actions>
                    <v-spacer></v-spacer>
                    <v-btn color="darken-1" @click="eDelete = false"> Cancel </v-btn>
                    <v-btn color="warning darken-1" @click="eDeleteConfirmed">
                        Proceed
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>
        <v-dialog v-model="eloadBadgeDataDialog">
            <v-card>
                <v-card-title>Load Preview Data</v-card-title>
                <v-divider></v-divider>
                <v-card-text>

                    <v-row>
                        <v-col cols="12"
                            sm="6"
                            md="3">
                            <v-text-field label="ID"
                                        v-model="eloadBadgeDataID"></v-text-field>
                        </v-col>
                    </v-row>
                </v-card-text>
                <v-divider></v-divider>
                <v-card-actions>
                    <v-spacer />
                    <v-btn color="blue darken-1"
                        @click="eloadBadgeDataDialog = false">
                        Cancel
                    </v-btn>
                    <v-btn color="blue darken-1"
                        @click="eloadBadgeData">
                        Load
                    </v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>


    </v-tab-item>
        <v-tab-item value="Webhooks">
        <webhook-template-list :contextCode="'S'" />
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
    mapActions,
    mapGetters
} from 'vuex';
import admin from '../../api/admin';
import {
    debounce
} from '@/plugins/debounce';
import { subTabEditorByQueryIdMixin } from '@/plugins/subTabEditorByQueryId.js';
import badgeSearchList from '@/components/badgeSearchList.vue';
import orderableList from '@/components/orderableList.vue';
import simpleList from '@/components/simpleList.vue';
import badgeTypeForm from '@/components/badgeTypeForm.vue';
import formQuestionEditList from '@/components/formQuestionEditList.vue';
import treeList from '@/components/treeList.vue';
import editBadgeAdmin from '@/components/editBadgeAdmin.vue';
import editDepartment from '@/components/editDepartment.vue';
import cellToggle from '@/components/datagridcell/toggleValue.vue';
import cellAssignedPositions from '@/components/datagridcell/cellAssignedPositions.vue';
import EmailTemplateEditor from '../../components/EmailTemplateEditor.vue';
import webhookTemplateList from '@/components/webhook/WebhookTemplateList.vue';

export default {
    components: {
        badgeSearchList,
        orderableList,
        badgeTypeForm,
        formQuestionEditList,
        treeList,
        editBadgeAdmin,
        editDepartment,
        simpleList,
        cellToggle,
        cellAssignedPositions,
        EmailTemplateEditor,
        webhookTemplateList
    },
    mixins: [subTabEditorByQueryIdMixin],
    props: [
        'subTabIx'
    ],
    data: () => ({
        subTabs: [{
            key: 'Badges',
            text: 'Badges',
            title: 'Badges',
            editor: {
                editObject: 'bSelected',
                editFunction: 'editBadge',
                dialogToggle: 'bEdit'
            }
        },
        {
            key: 'Types',
            text: 'Types',
            title: 'Types',
            editor: {
                editObject: 'btSelected',
                editFunction: 'editBadgeType',
                dialogToggle: 'btDialog'
            }
        },
        {
            key: 'Questions',
            text: 'Questions',
            title: 'Questions'
        },
        {
            key: 'Departments',
            text: 'Departments',
            title: 'Departments',
            editor: {
                editObject: 'dSelected',
                editFunction: 'editDepartment',
                dialogToggle: 'dDialog'
            }
        },
        {
            key: 'Mail',
            text: 'Mail',
            title: 'Mail',
            editor: {
                editObject: 'eSelected',
                editKey: 'name',
                editFunction: 'editEmailTemplate',
                dialogToggle: 'eEdit'
            }
        },
        {
            key: 'Webhooks',
            text: 'Webhooks',
            title: 'Webhook Templates'
        }

        ],
        listRemoveHeaders: [
            'time_checked_in'
        ],
        listAddHeaders: [
            {
                text:'Assigned Positions',
                value:'assignments'
            },
            {
                text: 'Secondary Email',
                value: 'notify_email'
            }],
        bSelected: {},
        bEdit: false,
        bModified: false,
        bSaved: false,
        bSavedDetails: {},
        bPrint: false,
        btAddHeaders: [{
            text: 'Name',
            value: 'name'
        }, {
            text: 'Dates Available',
            value: 'dates_available'
        }, {
            text: 'Price',
            value: 'price'
        }, {
            text: 'Active',
            value: 'active'
        }],
        btSelected: {},
        btDialog: false,

        dAddHeaders: [{
            text: 'Name',
            value: 'name'
        }, {
            text: 'Email',
            value: 'email_primary'
        }, {
            text: 'Active',
            value: 'active'
        }],
        dDialog: false,
        dMoving: false,
        dSelected: {},

        eAddHeaders: [{
            text: 'From',
            value: 'from'
        }, {
            text: 'CC',
            value: 'cc'
        }, {
            text: 'Subject',
            value: 'subject'
        }, {
            text: 'Active',
            value: 'active'
        }],
        eSelected: {},
        eEdit: false,
        eDelete: false,
        eIsNew: false,
        eExistingTemplates:[],
        eNameTranslation: {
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
            },
        },
        eloadBadgeDataDialog: false,
        eloadBadgeDataID: 0,

        loading: false,
        createError: '',
    }),
    computed: {
        ...mapGetters('products', {
            'allStaffPositions': 'allStaffPositions',
        }),
        listActions: function () {
            var result = [];
            //TODO: Detect permissions
            result.push({
                name: "edit",
                text: "Edit"
            });
            // result.push({
            //     name: "print",
            //     text: "Print"
            // });
            return result;
        },
        btActions: function () {
            var result = [];
            result.push({
                name: 'edit',
                text: 'Edit',
                icon: 'edit-pencil'
            });
            return result;
        },
        btFooterActions: function () {
            var result = [];
            result.push({
                name: 'create',
                text: 'Add',
                icon: 'plus'
            });
            return result;
        },
        dActions: function () {
            var result = [];
            result.push({
                name: "moveup",
                text: "Up"
            }, {
                name: "movedown",
                text: "Down"
            }, {
                name: 'edit',
                text: 'Edit',
                icon: 'edit-pencil'
            });
            return result;
        },
        eExistingTemplateNames() {
            return this.eExistingTemplates.map(item => item.name);
        },
        eActions: function() {
            var result = [];
            result.push({
                name: 'edit',
                text: 'Edit',
                icon: 'pencil'
            },);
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
        exportStaffPrettifiers() {
            return {
                'assignments': this.prettifyAssignments
            };
        },
    },
    methods: {
        checkPermission: () => {
            console.log('Hey! Listen!');
        },
        editBadge: function (selectedBadge) {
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
        saveBadge: function (sendStatus) {
            console.log('saving badge', this.bSelected);
            let that = this;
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
        prettifyAssignments: function(value,item) {
            let valueToUse = ''+value;
            if(item.assignments_positions) valueToUse = item.assignments_positions;
            if(valueToUse.length == 0 || valueToUse == '0') return '';
            return valueToUse.split(',').map((positionid) => {
                if (parseInt(positionid) == NaN) return '';
                let pos = this.allStaffPositions.find((position)=>position.Position_Id == positionid) || {
                    "Department_Id": 0,
                    "Department_Name": "Unknown",
                    "Position_Id": positionid,
                    "Position_Name": "Unknown position (" + positionid + ")",
                    "Position_IsExec": 0,
                    "Position_Active": 0
                };
                return (pos.Position_Active ? '' : '[INACTIVE]') +
                //(pos.Position_IsExec ? '👑 ' : '')  +
                pos.Department_Name + ': ' + pos.Position_Name;

            }).join('\r\n')
        },
        createBadgeType: function () {
            this.btDialog = true;
            this.btSelected = {};
        },
        editBadgeType: function (selectedBadgeType) {
            this.loading = true;
            var that = this;
            admin.genericGet('Staff/BadgeType/' + selectedBadgeType.id, null, (editBt) => {
                this.btDialog = true;
                this.btSelected = editBt;
                this.loading = false;
            }, () => {
                this.loading = false;
            })
        },
        
        sSetActive: function (id, active) {
            this.loading = true;
            var url = 'Staff/BadgeType/' + id;
            console.log("Saving BadgeType active state", id, active)
            admin.genericPost(url, { active }, (result) => {
                this.loading = false;
            }, () => {

            })
        },
        saveBadgeType: function () {
            var url = 'Staff/BadgeType';
            if (this.btSelected.id != undefined)
                url = url + '/' + this.btSelected.id;
            console.log("Saving badge type", this.btSelected)
            var that = this;
            admin.genericPost(url, this.btSelected, (editBt) => {

                this.btSelected = editBt;
                this.loading = false;
                this.btDialog = false;
            }, () => {
                this.loading = false;
            })
        },
        createDepartment: function () {
            this.dDialog = true;
            this.dSelected = {};
        },
        moveDepartmentUp: function (selectedDepartment) {
            //Hack! Probably should find a better way to refresh the departments list only
            this.loading = this.dMoving = true;
            admin.genericPost('Staff/Department/' + selectedDepartment.id + '/Move', { direction: true }, (results) => {
                this.loading = this.dMoving = false;
            },  () => {
                this.loading = this.dMoving = false;
            })
        },
        moveDepartmentDown: function (selectedDepartment) {
            this.loading = this.dMoving = true;
            admin.genericPost('Staff/Department/' + selectedDepartment.id + '/Move', { direction: false }, (results) => {
                this.loading = this.dMoving = false;
            },  () => {
                this.loading = this.dMoving = false;
            })
        },
        editDepartment: function (selectedDepartment) {
            this.loading = true;
            admin.genericGet('Staff/Department/' + selectedDepartment.id, null, (editBt) => {

                this.dSelected = editBt;
                this.dDialog = true;
                this.loading = false;
            }, () => {
                this.loading = false;
            })
        },
        saveDepartment: function () {
            var url = 'Staff/Department';
            if (this.dSelected.id != undefined)
                url = url + '/' + this.dSelected.id;
            console.log("Saving badge type", this.dSelected)
            admin.genericPost(url, this.dSelected, (editBt) => {

                //this.dSelected = editBt;
                this.loading = false;
                this.dDialog = false;
            }, () => {
                this.loading = false;
            })
        },
        editEmailTemplate: function(selectedEmailTemplate) {
            console.log(selectedEmailTemplate);
            this.loading = false;
            admin.genericGet('Mail/Template/S/' + selectedEmailTemplate.name, null, (editEmailTemplate) => {
                console.log('loaded EmailTemplate', editEmailTemplate)
                this.eSelected = editEmailTemplate;
                this.loading = false;
                this.eEdit = true;
                this.eIsNew = false;
            }, () => {
                this.loading = false;
            })
        },
        saveEmailTemplate: function() {
            var url = 'Mail/Template/S/' + this.eSelected.name;
            
            console.log("Saving Email Template", this.eSelected)
            admin.genericPut( url, this.eSelected, (editET) => {

                this.eSelected = editET;
                this.loading = false;
                this.eEdit = false;
            }, () => {
                this.loading = false;
            })
        },
        createEmailTemplate: function() {
            this.eEdit = true;
            this.eIsNew = true;
            this.eSelected = {};
        },
        eSetActive: function (name, active) {
            this.loading = true;
            var url = 'Mail/Template/S/' + name;
            console.log("Saving EmailTemplate active state", name, active)
            admin.genericPut( url, { active }, (result) => {
                this.eEdit = false;
                this.loading = false;
            }, () => {

            })
        },
        deleteEmailTemplate: function() {
            this.eDelete = true;
        },
        eDeleteConfirmed: function () {
            this.loading = true;
            var url = 'Mail/Template/S/' + this.eSelected.name;
            console.log("Deleting EmailTemplate", this.eSelected.name)
            admin.genericDelete( url, (result) => {
                this.eDelete = false;
                this.loading = false;
                this.eEdit = false;
            }, () => {

            })
        },
        eloadBadgeData() {

            admin.genericGet('Badge/CheckIn/S/' + this.eloadBadgeDataID, null, (badgeData) => {
                //Merge in the event info
                badgeData['event'] = this.$store.state.products.selectedEvent
                this.bSelected = badgeData;
                this.eloadBadgeDataDialog = false;
            }, function() {
                //Whoops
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
