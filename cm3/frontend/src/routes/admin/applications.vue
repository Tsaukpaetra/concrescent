<template>
    <v-tabs-items :value="subTabIx" touchless>
        <v-tab-item value="Submissions">
            <badgeSearchList v-if="context_id>0" :apiPath="'Application/' + context_code +'/Submission'"
                :context_code="context_code" :headerFirst="{
                                 text: currentContext.application_name1,
                                 value: 'real_name',
                             }" :headerSecond="{
                                 text: currentContext.application_name2,
                                 value: 'fandom_name',
                             }" :AddHeaders="listAddHeaders" :RemoveHeaders="listRemoveHeaders" showExport
                :exportPrettifiers="exportAssignmentPrettifiers" 
                :isEditingItem="sEdit" :actions="listActions" :footerActionsRight="[
                            {
                                text: 'Import',
                                name: 'import',
                                color:'blue lighten-2'
                            }
                            ]" @edit="editSubmission" @import="importSubmission">
                <template v-slot:[`item.id`]="{ item }">
                    <v-tooltip right>
                        <template v-slot:activator="{ on, attrs }">
                            <span v-bind="attrs" v-on="on">
                                [{{item.context_code}}{{item.display_id}}]</span>
                        </template>
                        {{item.id}}
                    </v-tooltip>
                </template>
                <template v-slot:[`item.assignments`]="{ item }">
                    <cellAssignments :assignment_id="item.id" 
                    :location_ids="item.assignments_locations.split(',').filter(x => x)"
                    :category_ids="item.assignments_categories.split(',').filter(x => x)"
                    >{{ item.assignments }}</cellAssignments>
                </template>
            </badgeSearchList>
            <v-dialog v-model="importSubmissionDialog" fullscreen scrollable hide-overlay>
                <v-card>

                    <v-card-title class="pa-0">
                        <v-toolbar dark flat color="primary">
                            <v-btn icon dark @click="importSubmissionDialog = false">
                                <v-icon>mdi-close</v-icon>
                            </v-btn>
                            <v-toolbar-title>Import Submission</v-toolbar-title>
                            <v-spacer></v-spacer>
                        </v-toolbar>
                    </v-card-title>
                    <v-card-text class="pa-0">
                        <importWizard></importWizard>
                    </v-card-text>
                </v-card>
            </v-dialog>
        </v-tab-item>

        <v-dialog v-model="sEdit" fullscreen scrollable hide-overlay>
            <v-card>
                <v-card-title class="pa-0">
                    <v-toolbar dark flat color="primary">
                        <v-btn icon dark @click="sEdit = false">
                            <v-icon>mdi-close</v-icon>
                        </v-btn>
                        <v-toolbar-title>Edit Submission</v-toolbar-title>
                        <v-spacer></v-spacer>
                        <v-toolbar-items>
                            <v-menu offset-y open-on-hover>
                                <template v-slot:activator="{ on, attrs }">
                                    <v-btn :color="sModified ? 'green' : 'primary'" dark v-bind="attrs" v-on="on">
                                        <v-icon>mdi-content-save</v-icon>
                                    </v-btn>
                                </template>
                                <v-list>
                                    <v-list-item @click="saveSubmission(true)">
                                        <v-list-item-title>
                                            Save and send status email
                                        </v-list-item-title>
                                    </v-list-item>
                                    <v-list-item @click="saveSubmission(false)">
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
                    <editBadgeAdmin v-model="sSelected" @save="saveSubmission" />
                </v-card-text>
            </v-card>
        </v-dialog>

        <v-dialog v-model="sSaved">

            <v-card>
                <v-card-title class="headline">Saved</v-card-title>
                <v-card-text>
                    Successfully saved.

                </v-card-text>
                <v-card-actions>
                    <v-spacer></v-spacer>
                    <v-btn color="primary" @click="sSaved = false">Ok</v-btn>
                </v-card-actions>
            </v-card>
        </v-dialog>

        <v-tab-item value="Badges">
            <badgeSearchList v-if="context_id>0" :apiPath="'Application/' + context_code +'/Applicant'"
                :context_code="context_code" :AddHeaders="listAddHeaders" :RemoveHeaders="listRemoveHeaders"
                :isEditingItem="bEdit" :actions="listActions" @edit="editBadge" />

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
                                <v-tooltip bottom>
                                    <template v-slot:activator="{ on, attrs }">
                                        <v-btn color="primary" dark
                                            v-bind="attrs"
                                            v-on="on"
                                            @click="eloadBadgeDataDialog = true">
                                            <v-icon>mdi-subdirectory-arrow-left</v-icon>
                                        </v-btn>
                                    </template>
                                    <span>Open parent submission</span>
                                </v-tooltip>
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
                        <EditSubbadge v-model="bSelected" @save="saveBadge" />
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
            <orderableList :apiPath="'Application/' + context_code +'/BadgeType'" :AddHeaders="btAddHeaders"
                :actions="btActions" :footerActions="btFooterActions" :isEditingItem="btDialog" @edit="editBadgeType"
                @create="createBadgeType" >
                <template v-slot:[`item.active`]="{ item }">
                    <cell-toggle v-model="item.active" @input="tSetActive(item.id, $event)"></cell-toggle>
                </template>
            </orderableList>

            <v-dialog v-model="btDialog" scrollable>

                <v-card>
                    <v-card-title class="headline">Edit Badge Type</v-card-title>
                    <v-divider></v-divider>
                    <v-card-text>

                        <badgeTypeForm v-model="btSelected" isGroup />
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
            <formQuestionEditList :context_code="context_code" />
        </v-tab-item>
        <v-tab-item value="Promos">

            <simpleList v-if="context_id>0" :apiPath="'Application/' + context_code +'/PromoCode'"
                :isEditingItem="pEdit" :AddHeaders="pAddHeaders" :actions="btActions" :footerActions="btFooterActions"
                show-expand @edit="editPromoCode" @create="createPromoCode">

                <template v-slot:[`item.discount`]="{ item }">
                    {{item.is_percentage ? "":"$"}}
                    {{item.discount}}
                    {{item.is_percentage ? "%":""}}
                </template>
                <template v-slot:[`item.active`]="{ item }">
                    <cell-toggle v-model="item.active" @input="pSetActive(item.id, $event)"></cell-toggle>
                </template>
                <template v-slot:expanded-item="{ headers, item }">
                    <td :colspan="headers.length">
                        <v-container flex>
                            <simpleList :apiPath="'Application/' + context_code +'/PromoCode/'+ item.id + '/Purchase'"
                                :headerKey="{
                                        text: 'ID',
                                        align: 'start',
                                        value: 'id',
                                    }" :AddHeaders="paAddHeaders" :RemoveHeaders="paRemoveHeaders" :actions="asActions"
                                @edit="editBadge">
                                <template v-slot:[`item.id`]="{ item }">
                                    <v-tooltip right>
                                        <template v-slot:activator="{ on, attrs }">
                                            <span v-bind="attrs" v-on="on">
                                                {{item.context_code}}{{item.display_id}}</span>
                                        </template>
                                        {{item.id}}
                                    </v-tooltip>
                                </template>
                            </simpleList>
                        </v-container>
                    </td>
                </template>
            </simpleList>
            <v-dialog v-model="pEdit" scrollable>

                <v-card>
                    <v-card-title class="headline">Edit Promo Code</v-card-title>
                    <v-divider></v-divider>
                    <v-card-text>
                        <promoCodeForm v-model="pSelected" :badge_types="contextBadges" />
                    </v-card-text>
                    <v-divider></v-divider>
                    <v-card-actions>
                        <v-spacer></v-spacer>
                        <v-btn color="default" @click="pEdit = false">Cancel</v-btn>
                        <v-btn color="primary" @click="savePromoCode">Save</v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>
        </v-tab-item>

        <v-tab-item value="Addons">

            <orderableList :apiPath="'Application/' + context_code +'/Addon'" :isEditingItem="aEdit"
                :AddHeaders="aAddHeaders" :actions="btActions" :footerActions="btFooterActions" show-expand
                internalKey="id" @edit="editAddon" @create="createAddon">

                <template v-slot:[`item.discount`]="{ item }">
                    {{item.is_percentage ? "":"$"}}
                    {{item.discount}}
                    {{item.is_percentage ? "%":""}}
                </template>
                <template v-slot:[`item.active`]="{ item }">
                    <cell-toggle v-model="item.active" @input="aSetActive(item.id, $event)"></cell-toggle>
                </template>

                <template v-slot:expanded-item="{ headers, item }">
                    <td :colspan="headers.length">
                        <v-container flex>
                            <simpleList :apiPath="'Application/' + context_code +'/Addon/'+ item.id + '/Purchase'"
                                :headerKey="{
                                        text: 'ID',
                                        align: 'start',
                                        value: 'application_id',
                                    }" :AddHeaders="asAddHeaders" :actions="asActions" @edit="editSubmissionFromAddon">
                                <template v-slot:[`item.application_id`]="{ item }">
                                    <v-tooltip right>
                                        <template v-slot:activator="{ on, attrs }">
                                            <span v-bind="attrs" v-on="on">
                                                [{{context_code}}{{item.display_id}}]</span>
                                        </template>
                                        {{item.application_id}}
                                    </v-tooltip>
                                </template>
                            </simpleList>
                        </v-container>
                    </td>
                </template>
            </orderableList>
            <v-dialog v-model="aEdit" scrollable>

                <v-card>
                    <v-card-title class="headline">Edit Addon</v-card-title>
                    <v-divider></v-divider>
                    <v-card-text>
                        <addonTypeForm v-model="aSelected" :badge_types="contextBadges" />
                    </v-card-text>
                    <v-divider></v-divider>
                    <v-card-actions>
                        <v-spacer></v-spacer>
                        <v-btn color="default" @click="aEdit = false">Cancel</v-btn>
                        <v-btn color="primary" @click="saveAddon">Save</v-btn>
                    </v-card-actions>
                </v-card>
            </v-dialog>
        </v-tab-item>
        <v-tab-item value="Mail">

        <simpleList :apiPath="'Mail/Template/' + context_code"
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
        <webhook-template-list :contextCode="context_code" />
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
import promoCodeForm from '@/components/promoCodeForm.vue';
import addonTypeForm from '@/components/addonTypeForm.vue';
import formQuestionEditList from '@/components/formQuestionEditList.vue';
import editBadgeAdmin from '@/components/editBadgeAdmin.vue';
import importWizard from '@/components/importWizard.vue';
import cellAssignments from '@/components/datagridcell/cellAssignments.vue';
import cellToggle from '@/components/datagridcell/toggleValue.vue';
import EmailTemplateEditor from '../../components/EmailTemplateEditor.vue';
import EditSubbadge from '../../components/editSubbadge.vue';
import webhookTemplateList from '@/components/webhook/WebhookTemplateList.vue';

export default {
    components: {
        badgeSearchList,
        orderableList,
        simpleList,
        badgeTypeForm,
        promoCodeForm,
        addonTypeForm,
        formQuestionEditList,
        editBadgeAdmin,
        EditSubbadge,
        importWizard,
        cellAssignments,
        cellToggle,
        EmailTemplateEditor,
        webhookTemplateList,
    },
    mixins: [subTabEditorByQueryIdMixin],
    props: [
        'subTabIx'
    ],
    data: () => ({
        subTabs:  [
            {
                key: 'Submissions',
                text: 'Submissions',
                title: 'Submissions',
                editor: {
                    editObject: 'sSelected',
                    editFunction: 'editSubmission',
                    dialogToggle: 'sEdit'
                }
            },
            {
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
                key: 'Promos',
                text: 'Promos',
                title: 'Promos',
                editor: {
                    editObject: 'pSelected',
                    editFunction: 'editPromoCode',
                    dialogToggle: 'pEdit'
                }
            },
            {
                key: 'Addons',
                text: 'Addons',
                title: 'Addons',
                editor: {
                    editObject: 'aSelected',
                    editFunction: 'editAddon',
                    dialogToggle: 'aEdit'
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
            'time_printed',
            'time_checked_in',
        ],
        listAddHeaders: [
            {
                text:'Approved Assn',
                value:'assignment_count'
            },{
                text:'Assignments',
                value:'assignments'
            },
        ],
        importSubmissionDialog: false,
        sSelected: {},
        sEdit: false,
        sModified: false,
        sSaved: false,
        sSavedDetails: {},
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
            text: 'Total Available',
            value: 'quantity'
        }, {
            text: 'Total Accepted',
            value: 'quantity_sold'
        }, {
            text: 'Total Remaining',
            value: 'quantity_remaining'
        }, {
            text: 'Price',
            value: 'price'
        }, {
            text: 'Active',
            value: 'active'
        }],
        btSelected: {},
        btDialog: false,
        pAddHeaders: [{
            text: 'Code',
            value: 'code'
        }, {
            text: 'Dates Available',
            value: 'dates_available'
        }, {
            text: 'Total Available',
            value: 'quantity'
        }, {
            text: 'Discount',
            value: 'discount'
        }, {
            text: 'Active',
            value: 'active'
        }],
        pSelected: {},
        pEdit: false,
        paAddHeaders: [{
            text: 'Real Name',
            value: 'real_name',
        }, {
            text: 'Fandom Name',
            value: 'fandom_name',
        }, {
            text: 'Payment Status',
            value: 'payment_status',
        }, {
            text: 'Badge Type',
            value: 'badge_type_name',
        }, ],
        paRemoveHeaders: [
            'time_printed',
            'time_checked_in'
        ],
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
        dSelected: {},
        aAddHeaders: [{
            text: 'Name',
            value: 'name'
        }, {
            text: 'Dates Available',
            value: 'dates_available'
        }, {
            text: 'Total Available',
            value: 'quantity'
        }, {
            text: 'Price',
            value: 'price'
        }, {
            text: 'Active',
            value: 'active'
        }],
        aSelected: {},
        aEdit: false,

        asAddHeaders: [{
            text: 'Real Name',
            value: 'real_name',
        }, {
            text: 'Fandom Name',
            value: 'fandom_name',
        }, {
            text: 'Payment Status',
            value: 'payment_status',
        }, ],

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
                text: 'Cart payment completed and application confirmed',
                tip: 'Transaction confirmation email, Sent when application confirms their acceptance by  paying or finishing the cart'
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
            'application-Accepted': {
                text: 'Application Completed',
                tip: 'Sent when application confirms their acceptance'
            },
            'application-Waitlisted': {
                text: 'Application Waitlisted',
                tip: 'Sent when application is waitlisted'
            },
            'subbadge-Completed': {
                text: 'Cart payment completed, message for sub-badges',
                tip: 'Transaction confirmation Badge email'
            },
            'subbadgeapplication-Accepted': {
                text: 'Application Completed for sub badges',
                tip: 'Sent when sending update on an accepted application'
            },
        },
        eloadBadgeDataDialog: false,
        eloadBadgeDataID: 0,

        loading: false,
        createError: '',
    }),
    computed: {
        ...mapGetters('products', {
            currentContext: 'selectedbadgecontext',
            contextBadges: 'contextBadges',
            locationEvents: 'locationEvents',
            locations: 'locations',
        }),
        pageTitle: function() {
            return 'Group Applications - ' + this.currentContext.name;
        },
        context_code: function() {
            return this.$route.params.context_code;
        },
        context_id: function() {
            return this.currentContext.id;
        },
        listActions: function() {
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
        btActions: function() {
            var result = [];
            result.push({
                name: 'edit',
                text: 'Edit',
                icon: 'edit-pencil'
            });
            return result;
        },
        btFooterActions: function() {
            var result = [];
            result.push({
                name: 'create',
                text: 'Add',
                icon: 'plus'
            });
            return result;
        },
        asActions: function() {
            var result = [];
            result.push({
                name: 'edit',
                text: 'Edit submission',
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
        exportAssignmentPrettifiers() {
            return {
                'assignment_count': this.prettifyAssignments
            };
        },
    },
    methods: {
        checkPermission() {
            console.log('Hey! Listen!');

            this.$emit('updateSubTitle', this.pageTitle);
        },
        ...mapActions(
            'products',[
                'getLocationEvents',
                'getLocations'
            ]
        ),
        editSubmission: function(selectedSubmission) {
            console.log('edit submission from grid', selectedSubmission);
            let that = this;
            that.loading = true;
            admin.genericGet('Application/' + this.context_code + '/Submission/' + selectedSubmission.id, null, function(editSubmission) {
                that.sSelected = editSubmission;
                that.loading = false;
                that.sEdit = true;
                that.$nextTick(() => {
                    that.sModified = false;
                })

            }, function() {
                that.loading = false;
            })
        },
        saveSubmission: function(sendStatus) {
            console.log('saving submission', this.sSelected);
            let that = this;
            that.loading = true;
            admin.genericPost('Application/' + this.context_code + '/Submission/' + this.sSelected.id + "?sendupdate=" + (sendStatus ? "true" : "false"), this.sSelected, function(SavedDetails) {
                that.sSelected = {};
                that.loading = false;
                that.sEdit = false;
                that.sSaved = true;
                that.sSavedDetails = SavedDetails;
                that.$nextTick(() => {
                    that.sModified = false;
                })

            }, function() {
                that.loading = false;
            })
        },
        importSubmission: function(){
            this.importSubmissionDialog = true;
        },
        prettifyAssignments: function(value,item) {
            let valueToUse = ''+value;
            if(item.assignments_ids) valueToUse = item.assignments_ids;
            if(valueToUse.length == 0 || valueToUse == '0') return '';
            return valueToUse.split(',').map((assignment_id) => {
                if (parseInt(assignment_id) == NaN) return '';
                let asn = this.locationEvents.find((assignment)=>assignment.id == assignment_id) || {
                    "id": 0,
                    "application_id": 0,
                    "location_id": 0,
                    "category_id": 0,
                };
                let loc = this.locations.find(l => l.id == asn.location_id) || {
                    "id": 0,
                    "short_code": "?",
                    "name": "[Unknown]",
                    "description": null
                }
                return ('[' + loc.short_code + '] ' + loc.name) + ': ' +
                asn.formatted_time_range;

            }).join('\r\n')
        },
        editBadge: function(selectedBadge) {
            console.log('edit badge selected from grid', selectedBadge);
            this.loading = true;
            admin.genericGet('Application/' + this.context_code +(selectedBadge.application_id != undefined ? '/Submission/' + selectedBadge.application_id :'' ) + '/Applicant/' + selectedBadge.id, null, (editBadge) => {
                this.bSelected = editBadge;
                this.loading = false;
                this.bEdit = true;
                this.$nextTick(() => {
                    this.bModified = false;
                })

            }, function() {
                this.loading = false;
            })
        },
        saveBadge: function(sendStatus) {
            console.log('saving badge', this.bSelected);
            this.loading = true;
            admin.genericPost('Application/' + this.context_code +'/Submission/' + this.bSelected.application_id + '/Applicant/' + this.bSelected.id + "?sendupdate=" + (sendStatus ? "true" : "false"), this.bSelected, (SavedDetails) => {
                this.bSelected = {};
                this.loading = false;
                this.bEdit = false;
                this.bSaved = true;
                this.bSavedDetails = SavedDetails;
                //Process assignment updates
                SavedDetails.assignments.forEach((e) =>{
                    if(e.action == 'deleted')
                        this.$store.commit('products/deleteLocationEvent', e);
                    else
                        this.$store.commit('products/updateLocationEvent', e);

                });

                this.$nextTick(() => {
                    this.bModified = false;
                })

            }, function() {
                this.loading = false;
            })
        },
        createBadgeType: function() {
            this.btDialog = true;
            this.btSelected = {};
        },
        editBadgeType: function(selectedBadgeType) {
            this.loading = true;
            admin.genericGet('Application/' + this.context_code + '/BadgeType/' + selectedBadgeType.id, null, (editBt) => {

                this.btSelected = editBt;
                this.btDialog = true;
                this.loading = false;
            }, () => {
                this.loading = false;
            })
        },
        saveBadgeType: function() {
            var url = 'Application/' + this.context_code + '/BadgeType';
            if (this.btSelected.id != undefined)
                url = url + '/' + this.btSelected.id;
            console.log("Saving badge type", this.btSelected)
            var that = this;
            admin.genericPost(url, this.btSelected, function(editBt) {

                that.btSelected = editBt;
                that.loading = false;
                that.btDialog = false;
            }, function() {
                that.loading = false;
            })
        },
        tSetActive: function (id, active) {
            this.loading = true;
            var url = 'Application/' + this.context_code + '/BadgeType/' + id;
            console.log("Saving badge type active state", id, active)
            admin.genericPost(url, { active }, (result) => {
                this.btDialog = false;
                this.loading = false;
            }, () => {

            })
        },
        createDepartment: function() {
            this.dDialog = true;
            this.dSelected = {};
        },
        editDepartment: function(selectedDepartment) {
            this.loading = true;
            var that = this;
            admin.genericGet('Application/' + this.context_code + '/Department/' + selectedDepartment.id, null, function(editBt) {

                that.dSelected = editBt;
                that.dDialog = true;
                that.loading = false;
            }, function() {
                that.loading = false;
            })
        },
        saveDepartment: function() {
            var url = 'Application/' + this.context_code + '/Department';
            if (this.dSelected.id != undefined)
                url = url + '/' + this.dSelected.id;
            console.log("Saving badge type", this.dSelected)
            var that = this;
            admin.genericPost(url, this.dSelected, function(editBt) {

                //that.dSelected = editBt;
                that.loading = false;
                that.dDialog = false;
            }, function() {
                that.loading = false;
            })
        },
        editPromoCode: function(selectedPromoCode) {
            console.log(selectedPromoCode);
            let that = this;
            that.loading = false;
            admin.genericGet('Application/' + this.context_code + '/PromoCode/' + selectedPromoCode.id, null, function(editPromoCode) {
                console.log('loaded PromoCode', editPromoCode)
                that.pSelected = editPromoCode;
                that.loading = false;
                that.pEdit = true;
            }, function() {
                that.loading = false;
            })
        },
        savePromoCode: function() {
            var url = 'Application/' + this.context_code + '/PromoCode';
            if (this.pSelected.id != undefined)
                url = url + '/' + this.pSelected.id;
            console.log("Saving Promo Code", this.pSelected)
            var that = this;
            admin.genericPost(url, this.pSelected, function(editPC) {

                that.pSelected = editPC;
                that.loading = false;
                that.pEdit = false;
            }, function() {
                that.loading = false;
            })
        },
        createPromoCode: function() {
            this.pEdit = true;
            this.pSelected = {};
        },
        pSetActive: function (id, active) {
            this.loading = true;
            var url = 'Application/' + this.context_code + '/PromoCode/' + id;
            console.log("Saving PromoCode active state", id, active)
            admin.genericPost(url, { active }, (result) => {
                this.pEdit = false;
                this.loading = false;
            }, () => {

            })
        },

        editAddon: function(selectedAddon) {
            console.log(selectedAddon);
            let that = this;
            that.loading = false;
            admin.genericGet('Application/' + this.context_code + '/Addon/' + selectedAddon.id, null, function(editAddon) {
                console.log('loaded Addon', editAddon)
                that.aSelected = editAddon;
                that.loading = false;
                that.aEdit = true;
            }, function() {
                that.loading = false;
            })
        },
        saveAddon: function() {
            var url = 'Application/' + this.context_code + '/Addon';
            if (this.aSelected.id != undefined)
                url = url + '/' + this.aSelected.id;
            console.log("Saving Addon", this.aSelected)
            var that = this;
            admin.genericPost(url, this.aSelected, function(editA) {

                that.aSelected = editA;
                that.loading = false;
                that.aEdit = false;
            }, function() {
                that.loading = false;
            })
        },
        createAddon: function() {
            this.aEdit = true;
            this.aSelected = {};
        },
        aSetActive: function (id, active) {
            this.loading = true;
            var url = 'Application/' + this.context_code + '/Addon/' + id;
            console.log("Saving badge type active state", id, active)
            admin.genericPost(url, { active }, (result) => {
                this.aEdit = false;
                this.loading = false;
            }, () => {

            })
        },
        editSubmissionFromAddon: function(selectedSubmission) {
            console.log('edit submission from addon grid', selectedSubmission);
            let that = this;
            that.loading = true;
            admin.genericGet('Application/' + this.context_code + '/Submission/' + selectedSubmission.application_id, null, function(editSubmission) {
                that.sSelected = editSubmission;
                that.loading = false;
                that.sEdit = true;
                that.$nextTick(() => {
                    that.sModified = false;
                })

            }, function() {
                that.loading = false;
            })
        },

        editEmailTemplate: function(selectedEmailTemplate) {
            console.log(selectedEmailTemplate);
            this.loading = false;
            admin.genericGet('Mail/Template/' + this.context_code + '/' + selectedEmailTemplate.name, null, (editEmailTemplate) => {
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
            var url = 'Mail/Template/' + this.context_code + '/' + this.eSelected.name;
            
            console.log("Saving Email Template", this.eSelected)
            admin.genericPut(url, this.eSelected, (editET) => {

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
            var url = 'Mail/Template/' + this.context_code + '/' + name;
            console.log("Saving EmailTemplate active state", name, active)
            admin.genericPut(url, { active }, (result) => {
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
            var url = 'Mail/Template/' + this.context_code + '/' + this.eSelected.name;
            console.log("Deleting EmailTemplate", this.eSelected.name)
            admin.genericDelete(url, (result) => {
                this.eDelete = false;
                this.loading = false;
                this.eEdit = false;
            }, () => {

            })
        },
        eloadBadgeData() {

            admin.genericGet('Application/' + this.context_code + '/Submission/' + this.eloadBadgeDataID, null, (badgeData) => {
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
        async $route() {
            console.log('Context?', this.context_code)
            await this.$store.dispatch('products/selectContext', this.context_code);
            this.$nextTick(this.checkPermission);
            this.btDialog = this.btDialog;
        },
        bSelected(newBadgeData) {
            this.bModified = true;
        },
    },
    async created() {
        this.$emit('updateSubTabs', this.subTabs);
        console.log('Context!', this.context_code)
        this.loading = true;
        //Wait until we have context info
        await new Promise((resolve, reject) => {
            var triesLeft = 10;
            const interval = setInterval(async () => {
                if (this.$store.getters['products/gotBadgeContexts']) {
                    console.log('contexts are loaded for application')
                    resolve();
                    clearInterval(interval);
                } else if (triesLeft <= 1) {
                    resolve();
                    clearInterval(interval);
                }
                triesLeft--;
            }, 200);
        })

        await this.$store.dispatch('products/selectContext', this.context_code);
        await this.getLocations();
        await this.getLocationEvents();
        this.loading = false;
        this.checkPermission();
        //this.doSearch();
    }
};
</script>
