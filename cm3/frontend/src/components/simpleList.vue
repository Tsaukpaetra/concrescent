<template>
<v-data-table :options.sync="tableOptions"
              :server-items-length="totalResults"
              :loading="loading"
              :headers="headers"
              multi-sort
              :dense="dense"
              :items="tableResults"
              :item-key="resolvedItemKey"
              class="elevation-1 fill-height"
              :show-expand='showExpand'
              :show-select='showSelect'
              :single-select='singleSelect'
              @item-selected="doEmit('item-selected',$event)"
              @toggle-select-all="doEmit('toggle-select-all',$event)"
              :value="value"
              @input="doEmit('input',$event)"
              @item-expanded="doEmit('item-expanded',$event)"
              :search="searchText"
            :group-by="groupBy"  @update:group-by="$emit('update:group-by', $event)"
            :group-desc="groupDesc"
            :show-group-by="showGroupBy"
            >

    <template v-slot:top>
        <slot name="top" :doSearch="doSearch">
            <v-text-field
            v-model="searchText"
            label="Search"
            clearable
            append-outer-icon="mdi-refresh"
            @click:append-outer="doSearch"
            class="mx-4"
            ></v-text-field>
        </slot>
    </template>
    <template v-slot:[`item.__actions`]="{ item }">
        <slot name="item.__actions" :doSearch="doSearch">
        <div class="d-inline-flex">
            <v-tooltip v-for="(action, index) in actions" :key="action.name" top
                :disabled="!action.text || ($vuetify.breakpoint.mdAndUp && !action.iconOnly)">
                <template v-slot:activator="{ on, attrs }">
                    <v-btn dense depressed v-bind="attrs" v-on="on" :color="action.color || 'default'"
                        :icon="!!action.icon && (action.iconOnly || $vuetify.breakpoint.smAndDown || !action.text)"
                        :class="{
                            'rounded-r-0': index < actions.length - 1,
                            'rounded-l-0': index > 0
                        }" :style="{
                            border: '1px solid rgba(0, 0, 0, 0.12)',
                            marginLeft: '-1px',
                            borderRadius: (index === 0 ? (actions.length == 1 ? '4px 4px 4px 4px' : '4px 0 0 4px') : index === actions.length - 1 ? '0 4px 4px 0' : '0') + ' !important'
                        }" @click="doEmit(action.name, item)">
                        <v-icon
                            v-if="!!action.icon && (action.iconOnly || !action.text || $vuetify.breakpoint.smAndDown)"
                            :color="action.color || ''">
                            mdi-{{ action.icon }}
                        </v-icon>

                        <span v-else-if="!!action.text">
                            {{ action.text }}
                        </span>
                    </v-btn>
                </template>

                <span>{{ action.text }}</span>
            </v-tooltip>
        </div>
        </slot>
    </template>
    <template v-slot:[`footer.prepend`]>
  <slot name="footer.prepend" :doSearch="doSearch">
        <v-tooltip v-for="(action, index) in footerActions" :key="action.name" top
            :disabled="!action.text || ($vuetify.breakpoint.mdAndUp && !action.iconOnly)">
            <template v-slot:activator="{ on, attrs }">
                <v-btn dense depressed v-bind="attrs" v-on="on" :color="action.color || 'default'"
                    :icon="!!action.icon && (action.iconOnly || $vuetify.breakpoint.smAndDown || !action.text)"
                    :class="{
                        'ma-2': true,
                        'rounded-r-0': index < footerActions.length - 1,
                        'rounded-l-0': index > 0
                    }" :style="{
                        border: '1px solid rgba(0, 0, 0, 0.12)',
                        marginLeft: '-1px',
                        borderRadius: (index === 0 ? (footerActions.length == 1 ? '4px 4px 4px 4px' : '4px 0 0 4px') : index === footerActions.length - 1 ? '0 4px 4px 0' : '0') + ' !important'
                    }" @click="doEmit(action.name)">
                    <v-icon
                        v-if="!!action.icon && (action.iconOnly || !action.text || $vuetify.breakpoint.smAndDown)"
                        :color="action.color || ''">
                        mdi-{{ action.icon }}
                    </v-icon>

                    <span v-else-if="!!action.text">
                        {{ action.text }}
                    </span>
                </v-btn>
            </template>

            <span>{{ action.text }}</span>
        </v-tooltip>
        <v-spacer/>
        <v-tooltip v-for="(action, index) in footerActionsRight" :key="action.name" top
            :disabled="!action.text || ($vuetify.breakpoint.mdAndUp && !action.iconOnly)">
            <template v-slot:activator="{ on, attrs }">
                <v-btn dense depressed v-bind="attrs" v-on="on" :color="action.color || 'default'"
                    :icon="!!action.icon && (action.iconOnly || $vuetify.breakpoint.smAndDown || !action.text)"
                    :class="{
                        'ma-2': true,
                        'rounded-r-0': index < footerActionsRight.length - 1,
                        'rounded-l-0': index > 0
                    }" :style="{
                        border: '1px solid rgba(0, 0, 0, 0.12)',
                        marginLeft: '-1px',
                        borderRadius: (index === 0 ? (footerActionsRight.length == 1 ? '4px 4px 4px 4px' : '4px 0 0 4px') : index === footerActionsRight.length - 1 ? '0 4px 4px 0' : '0') + ' !important'
                    }" @click="doEmit(action.name, slotData)">
                    <v-icon
                        v-if="!!action.icon && (action.iconOnly || !action.text || $vuetify.breakpoint.smAndDown)"
                        :color="action.color || ''">
                        mdi-{{ action.icon }}
                    </v-icon>

                    <span v-else-if="!!action.text">
                        {{ action.text }}
                    </span>
                </v-btn>
            </template>

            <span>{{ action.text }}</span>
        </v-tooltip>
        <v-dialog
            v-model="isExporting"
            scrollable
            max-width="500"
            persistent
        >
            <template v-slot:activator="{ on, attrs }">
            <v-btn v-if="showExport"
                color="blue lighten-2"
                dark
                v-bind="attrs"
                v-on="on"
                class="ma-2"
            >
                Export
            </v-btn>
            </template>

            <v-card>
                <v-card-title class="headline">Export List</v-card-title>
                <v-divider></v-divider>
                <v-card-text>
                <v-container>
                    <v-row>
                        <v-col
                        cols="12"
                        sm="8">
                        <p>Format</p>

                        <v-btn-toggle v-model="optionExportFormat">
                            <v-btn value="json">
                            JSON
                            </v-btn>
                            <v-btn value="csv">
                            CSV
                            </v-btn>
                            <v-btn value="xls">
                            XLS (HTML)
                            </v-btn>
                            </v-btn-toggle>
                        </v-col>
                        <v-col
                        cols="12"
                        sm="4">
                        <p>Internal Header names</p>

                        <v-switch
                            v-model="optionExportRawHeaders"
                            ></v-switch>
                        </v-col>
                </v-row>
                </v-container>
                </v-card-text>

                <v-divider></v-divider>
                <v-card-actions>
                    <v-spacer></v-spacer>
                    <v-btn color="default"
                            @click="isExporting = false">Cancel</v-btn>
                    <v-btn color="primary"
                            :loading="loading"
                            @click="doExport">Export!</v-btn>
                </v-card-actions>

            </v-card>
        </v-dialog>
        </slot>
    </template>
    <!--courtesy https://gist.github.com/loilo/73c55ed04917ecf5d682ec70a2a1b8e2 -->
    <slot v-for="(_, name) in forwardedSlots"
          :name="name"
          :slot="name" />
    <template
        v-for="name in forwardedScopedSlots"
        :slot="name"
        slot-scope="slotData"
        >
        <slot :name="name" v-bind="slotData" :doSearch="doSearch" />
    </template>
</v-data-table>
</template>

<script>
import admin from '../api/admin';
import { exportTableMixin } from '@/plugins/exportTableMixin';
import {
    debounce
} from '@/plugins/debounce';
export default {
    components: {},
    mixins: [exportTableMixin],
    props: {
        'apiPath': {
            type: String
        },
        'apiAddParams': {
            type: Object,
            default () {
                return {};
            }
        },
        'search': {
            type: String,
            default () {
                return '';
            }
        },
        'actions': {
            type: Array
        },
        'internalKey': {
            type:  [String, Function],
            default () {
                return 'id';
            }
        },
        'headerKey': {
            type: Object,
            default () {
                return {
                    text: 'ID',
                    align: 'start',
                    value: 'id',
                };
            }
        },
        'AddHeaders': {
            type: Array
        },
        'RemoveHeaders': {
            type: Array
        },
        'footerActions': {
            type: Array
        },
        'footerActionsRight': {
            type: Array
        },
        'isEditingItem': {
            type: Boolean
        },
        'showExpand': {
            type: Boolean
        },
        'showExport':{
            type: Boolean
        },
        'dense': {
            type: Boolean
        },
        'showSelect': {
            type: Boolean
        },
        'singleSelect': {
            type: Boolean
        },
        'value': {
            type: Array
        },
        'groupBy' :{
            type: String
        },
        'groupDesc' :{
            type: Boolean
        },
        'showGroupBy' :{
            type: Boolean
        },
        exportPrettifiers: {
            type: Object,
            default: () => ({})
        },
    },
    data() {
        return {

            searchText: this.search || '',
            loading: false,
            isExporting:false,
            tableOptions: {},
            tableResults: [],
            totalResults: 0,
        };
    },
    computed: {
        resolvedItemKey() {
            // If internalKey is a non-empty string AND exists on the first result, use it directly
            if (typeof this.internalKey === 'string' && this.internalKey) {
                if (!this.tableResults.length || this.tableResults[0][this.internalKey] !== undefined) {
                    return this.internalKey;
                }
            }
            return '_vTableKey';
        },
        headers() {
            var result = [this.headerKey, {
                text: 'Actions',
                value: '__actions',
                sortable: false
            }];
            var rmv = this.RemoveHeaders || [];
            var inc = this.AddHeaders || [];
            var that = this;
            result = result.filter(item => !rmv.includes(item.value)).concat(inc);
            //Ensure the "Actions" header is last
            var actionsIx = result.findIndex(item => item.value == '__actions');
            if (actionsIx > -1)
                result.push(result.splice(actionsIx, 1)[0]);
            return result;
        },
        availableHeaders() {
            //Simple list doesn't have any configuration so wysiwyg
            return this.headers.filter(h => h.value != '__actions');
        },
        displayedHeaders() {
            //Simple list doesn't have any configuration so wysiwyg
            return this.headers.filter(h => h.value != '__actions').map(h => h.value);
        },
        exportBuiltinPrettifiers() {
            //Simple list doesn't have any configuration so wysiwyg
            return {};
        },
        pageOptionsForGet: function(){
            const pageOptions = [
                'sortBy',
                'sortDesc',
                'page',
                'itemsPerPage'
            ].reduce((a, e) => (a[e] = this.tableOptions[e], a),  {...this.apiAddParams});
            if (this.searchText) pageOptions['find'] = this.searchText;
            if (this.context_code) pageOptions['context_code'] = this.context_code;
            //If exporting, force pagination to all
            if(this.isExporting) {
                pageOptions['itemsPerPage'] = -1;
                pageOptions['page'] = 1;
            }
            return pageOptions;
        },
        isSorting() {
            return this.tableOptions.sortBy.length > 0;
        },
        forwardedSlots() {
            const overridden = ['top', 'item.__actions', 'footer.prepend'];
            return Object.keys(this.$slots).filter(name => !overridden.includes(name));
        },
        forwardedScopedSlots() {
            const overridden = ['top', 'item.__actions', 'footer.prepend'];
            return Object.keys(this.$scopedSlots).filter(name => !overridden.includes(name));
        },
    },
    methods: {

        doSearch: debounce(function() {
            this.loading = true;
            admin.genericGetList(this.apiPath, this.pageOptionsForGet, (results, total) => {
                //Mutate the results if we're using a composite/function key:
                results.forEach((item, index) => {
                    if (!item || typeof item !== 'object') return;

                    let keyVal;
                    if (typeof this.internalKey === 'function') {
                        keyVal = this.internalKey(item);
                    } else if (typeof this.internalKey === 'string' && this.internalKey && item[this.internalKey] !== undefined) {
                        keyVal = item[this.internalKey];
                    } else {
                        // Deterministic content hash so expanded state survives server-side sorting/filtering
                        keyVal = `${JSON.stringify(item)}_${index}`;
                    }

                    Object.defineProperty(item, '_vTableKey', {
                        value: keyVal,
                        enumerable: false,
                        configurable: true,
                        writable: true
                    });
                });
                this.tableResults = results;
                this.totalResults = total;
                this.loading = false;
                
                this.doEmit('update:results',results);
                this.doEmit('update:totalcount',total);

                //If they're on a page that apparently doesn't exist
                if(results.length == 0 && total != 0){
                    this.tableOptions['page'] = 1;
                }
            })
        }, 300),
        doEmit: function(eventName, item) {
            this.$emit(eventName, item);
        },
    },
    watch: {
        search: function(newSearch) {
            this.searchText = newSearch;
        },
        searchText: function(newSearch) {
            this.doSearch();
            this.$emit('update:search', newSearch);
        },
        isEditingItem: function(newEditing) {
            if (!newEditing)
                this.doSearch();
        },
        tableOptions: {
            handler() {
                //If server side pagination is disabled, don't ask the server for new data
                if(this.totalResults != undefined)
                this.doSearch()
            },
            deep: true,
        },
        apiPath() {
            this.doSearch();
        },       
        apiAddParams: {
            handler() {
                this.doSearch()
            },
            deep: true,
        },
    }
};
</script>
