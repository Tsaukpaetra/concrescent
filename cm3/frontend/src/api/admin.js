import axios from './axiosWrap'; // Uses the interceptor for URL and Token

export default {
    /**
     * Default boilerplate function for standard requests
     */
    _request(method, path, data, cb, errorCb) {
        const request = axios({
            method: method,
            url: path,
            data: data
        });

        request
            .then((response) => {
                // If a callback exists, pass the data
                if (typeof cb === 'function') {
                    cb(response.data);
                }
            })
            .catch((error) => {
                // If an error callback exists, pass the response data (or error object)
                if (typeof errorCb === 'function') {
                    errorCb(error.response?.data || error);
                }
            });
    },

    contextToPrefix(context_code) {
        switch (context_code) {
            case 'A': return 'Attendee';
            case 'S': return 'Staff';
            default: return 'Application/' + context_code;
        }
    },

    // --- GENERIC METHODS ---

    genericGet(path, params, cb, errorCb) {
        const qparams = new URLSearchParams({...params}).toString();
        const url = qparams.length > 0 ? `${path}?${qparams}` : path;
        this._request('get', url, null, cb, errorCb);
    },

    genericPost(path, data, cb, errorCb) {
        this._request('post', path, data, cb, errorCb);
    },

    genericPut(path, data, cb, errorCb) {
        this._request('put', path, data, cb, errorCb);
    },

    genericPatch(path, data, cb, errorCb) {
        this._request('patch', path, data, cb, errorCb);
    },

    genericDelete(path, cb, errorCb) {
        this._request('delete', path, null, cb, errorCb);
    },

    genericGetList(path, params, cb, errorCb) {
        const qparams = new URLSearchParams({...params}).toString();
        const url = qparams.length > 0 ? `${path}?${qparams}` : path;
        
        // Special case for GetList because it returns extra header data (total rows)
        axios.get(url)
            .then(res => {
                const totalRows = res.headers['x-total-rows'] ? parseInt(res.headers['x-total-rows']) : undefined;
                if (typeof cb === 'function') cb(res.data, totalRows);
            })
            .catch(err => { if (typeof errorCb === 'function') errorCb(err.response?.data || err); });
    },

    // --- BADGE CHECKIN METHODS ---

    badgeCheckinSearch(searchText, pageOptions, cb, errorCb) {
        const params = new URLSearchParams({ "find": searchText, ...pageOptions }).toString();
        // Use specialized logic for search because it needs the x-total-rows header
        axios.get(`Badge/CheckIn?${params}`)
            .then(res => {
                const totalRows = parseInt(res.headers['x-total-rows']);
                if (typeof cb === 'function') cb(res.data, totalRows);
            })
            .catch(err => { if (typeof errorCb === 'function') errorCb(err.response?.data || err); });
    },

    badgeCheckinFetch(context, id, cb, errorCb) {
        this._request('get', `Badge/CheckIn/${context}/${id}`, null, cb, errorCb);
    },

    badgeCheckinSave(badgeData, cb, errorCb) {
        this._request('post', `Badge/CheckIn/${badgeData.context_code}/${badgeData.id}/Update`, badgeData, cb, errorCb);
    },

    badgeCheckinGetPayment(context, id, cb, errorCb) {
        this._request('get', `Badge/CheckIn/${context}/${id}/GetPayment`, null, cb, errorCb);
    },

    badgeCheckinConfirmPayment(context, id, payData, cb, errorCb) {
        this._request('post', `Badge/CheckIn/${context}/${id}/PostPayment`, payData, cb, errorCb);
    },

    badgeCheckinFinish(context, id, cb, errorCb) {
        this._request('post', `Badge/CheckIn/${context}/${id}/Finish`, null, cb, errorCb);
    },

    // --- ADMIN / PROMISE-BASED METHODS ---
    // Note: We use the standard axios directly here to return actual Promises to the caller

    getEventInfo() {
        return axios.get('System/EventInfo').then(res => res.data);
    },

    getBadgeContexts() {
        return axios.get('Group?includeDefault=true').then(res => res.data);
    },

    getBadges(context_code, override_code, cb, errorCb) {
        const path = `${this.contextToPrefix(context_code)}/BadgeTypeAll`;
        this._request('get', path, null, cb, errorCb);
    },

    getAddons(context_code, override_code, cb, errorCb) {
        const path = `${this.contextToPrefix(context_code)}/AddonAll`;
        this._request('get', path, null, cb, errorCb);
    },

    getQuestions(context_code,  cb, errorCb) {
        const path = `Form/Question/${context_code}/All`;
        this._request('get', path, null, cb, errorCb);
    },

    getLocations() {
        return axios.get('Location').then(res => res.data);
    },

    getLocationCategories() {
        return axios.get('LocationCategory').then(res => res.data);
    },

    getLocationEvents() {
        return axios.get('Location/Assignments').then(res => res.data);
    },

    getAllStaffPositions() {
        return axios.get('Staff/Department/AllPositions').then(res => res.data);
    },

    // --- EVENT IMPORT/EXPORT ---

    /**
     * Export event configuration data for the import wizard.
     * Event ID is resolved from the user's token automatically.
     * @param {string[]} include - Array of entity types to include
     *   ('groups', 'promos', 'questions', 'templates', 'locations',
     *    'location_categories', 'format_maps', 'formats')
     *   Note: badge types, addons, and their mappings are nested under 'groups'
     * @param {string[]} contextCodes - Optional filter by context codes
     * @returns {Promise<Object>} The exported data object
     */
    exportEventData(include, contextCodes) {
        return axios.post('System/EventInfo/export', {
            include: include || [],
            context_codes: contextCodes || [],
        }).then(res => res.data);
    },

    /**
     * Import event configuration data from an exported JSON blob.
     * @param {Object} data - The full exported data object
     * @param {Object} options - Import options
     * @param {boolean} options.dry_run - Preview without writing
     * @param {string} options.mode - 'create' or 'upsert'
     * @param {string[]} options.context_codes - Filter context codes
     * @returns {Promise<Object>} Import results summary
     */
    importEventData(data, options) {
        return axios.post('System/EventInfo/import', {
            ...data,
            options: options || {},
        }).then(res => res.data);
    },

    // --- WEBHOOK METHODS ---

    // Webhook Instance CRUD
    getWebhookInstances(params, cb, errorCb) {
        this.genericGetList('Webhook/Instance', params, cb, errorCb);
    },
    getWebhookInstance(id, cb, errorCb) {
        this.genericGet('Webhook/Instance/' + id, null, cb, errorCb);
    },
    saveWebhookInstance(data, isNew, cb, errorCb) {
        const url = isNew ? 'Webhook/Instance' : 'Webhook/Instance/' + data.id;
        const method = isNew ? 'genericPost' : 'genericPut';
        this[method](url, data, cb, errorCb);
    },
    deleteWebhookInstance(id, cb, errorCb) {
        this.genericDelete('Webhook/Instance/' + id, cb, errorCb);
    },

    // Webhook Templates — instance_id first, context_code in path
    // List: GET /Template/*/{context_code}
    // Create: POST /Template/{instance_id}/{context_code}
    // Single: GET/PUT/DELETE /Template/{instance_id}/{context_code}/{name}
    getWebhookTemplates(context, params, asEventAdmin, cb, errorCb) {
        const url = asEventAdmin ?'Webhook/Template/*/' + context :
        `${this.contextToPrefix(context)}/Webhook/Template/*`;
        this.genericGetList(url, params, asEventAdmin, cb, errorCb);
    },
    getWebhookTemplate(context, instanceId, name, asEventAdmin, cb, errorCb) {
        const url = asEventAdmin ?'Webhook/Template/' + instanceId + '/' + context + '/' + name:
        `${this.contextToPrefix(context)}/Webhook/Template/${instanceId}/${name}`;
        this.genericGet(url, null, cb, errorCb);
    },
    saveWebhookTemplate(context, data, isNew, asEventAdmin, cb, errorCb) {
        let url = asEventAdmin ?'Webhook/Template/' + data.instance_id + '/' + context :
        `${this.contextToPrefix(context)}/Webhook/Template/${data.instance_id}`;
        url += isNew
            ? ''
            : '/' + data.name;
        const method = isNew ? 'genericPost' : 'genericPut';
        this[method](url, data, cb, errorCb);
    },
    deleteWebhookTemplate(context, data, asEventAdmin, cb, errorCb) {
        const url = asEventAdmin ?'Webhook/Template/' + data.instance_id + '/' + context + '/' + data.name:
        `${this.contextToPrefix(context)}/Webhook/Template/${data.instance_id}/${data.name}`;
        this.genericDelete(url, cb, errorCb);
    },
    renderWebhookTemplate(context, instanceId, name, payload, asEventAdmin, cb, errorCb) {
        const url = asEventAdmin ?'Webhook/Template/' + instanceId + '/' + context + '/' + data.name:
        `${this.contextToPrefix(context)}/Webhook/Template/${instanceId}/${data.name}`;
        this.genericPatch(url, payload || {}, cb, errorCb);
    },

    // Webhook Logs
    getWebhookLogs(params, asEventAdmin, cb, errorCb) {
        const url = asEventAdmin ?'Webhook/Log':
        `${this.contextToPrefix(params.context_code)}/Webhook/Log/${params.instance_id}/${params.name}`;
        this.genericGetList(url, params, cb, errorCb);
    },
    getWebhookLogEntry(entry, asEventAdmin, cb, errorCb) {
        const url = asEventAdmin ?'Webhook/Log/' + entry.id:
        `${this.contextToPrefix(entry.context_code)}/Webhook/Log/${entry.instance_id}/${entry.template_name}/${entry.id}`;
        this.genericGet(url, null, cb, errorCb);
    },
    resendWebhookLog(entry, asEventAdmin, cb, errorCb) {
        const url = asEventAdmin ?'Webhook/Log/' + entry.id + '/Resend':
        `${this.contextToPrefix(entry.context_code)}/Webhook/Log/${entry.instance_id}/${entry.template_name}/${entry.id}/Resend`;
        this.genericPost(url, null, cb, errorCb);
    },
    downloadWebhookHar(entry, asEventAdmin, cb, errorCb) {
        const url = asEventAdmin ?'Webhook/Log/' + entry.id + '/Resend':
        `${this.contextToPrefix(entry.context_code)}/Webhook/Log/${entry.instance_id}/${entry.template_name}/${entry.id}/Har`;
        axios.get(url, { responseType: 'blob' })
            .then(res => {
                if (typeof cb === 'function') cb(res);
            })
            .catch(err => { if (typeof errorCb === 'function') errorCb(err.response?.data || err); });
    },

    // Provider list
    getWebhookProviders(cb, errorCb) {
        this.genericGetList('Webhook/Provider', null, cb, errorCb);
    },

    // Load a provider-specific disk template for auto-fill
    getProviderDiskTemplate(providerKey, context, name, cb, errorCb) {
        this.genericGet('Webhook/Template/Disk/' + context + '/' + name + '?provider_key=' + providerKey, null, cb, errorCb);
    },
};