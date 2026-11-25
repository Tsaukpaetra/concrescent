<template>
    <div class="schema-json-editor-wrapper">
        <JsonEditorVue  ref="editor" :value="normalizedValue" :mode="mode" :validator="schemaValidator"
            :onRenderContextMenu="handleRenderContextMenu" v-bind="$attrs" v-on="$listeners" />

        <!-- 1. Guided Schema Insertion Picker -->
        <v-menu v-model="schemaMenu.show" :position-x="schemaMenu.x" :position-y="schemaMenu.y" absolute offset-y
            :close-on-content-click="false" max-width="440">
            <v-card width="420">
                <v-card-title class="text-subtitle-2 py-2 px-3 grey lighten-4 draggable-menu-header"
                    @mousedown="startDrag($event, 'schemaMenu')">
                    <v-icon small class="mr-2">mdi-playlist-plus</v-icon>
                    <span>{{ insertionMenuTitle }}</span>
                    <v-spacer />
                    <v-btn icon x-small @mousedown.stop @click="schemaMenu.show = false">
                        <v-icon small>mdi-close</v-icon>
                    </v-btn>
                </v-card-title>

                <v-divider />

                <div class="pa-2">
                    <v-text-field v-model="schemaMenu.search" dense outlined hide-details autofocus clearable
                        placeholder="Filter available options..." prepend-inner-icon="mdi-magnify" />
                </div>

                <v-list dense style="max-height: 350px; overflow-y: auto;">
                    <template v-for="option in filteredSchemaOptions">
                        <v-list-item :key="option.id" @click="handleOptionRowClick(option)">
                            <v-list-item-content class="py-2">
                                <v-list-item-title class="font-weight-medium d-flex align-center">
                                    <span>{{ option.key || option.label }}</span>
                                    <span v-if="option.title && option.key && option.title !== option.key"
                                        class="text-caption grey--text text--darken-1 ml-1">
                                        ({{ option.title }})
                                    </span>
                                    <v-chip v-if="option.required" x-small color="amber lighten-4"
                                        text-color="amber darken-4" class="ml-2">
                                        Required
                                    </v-chip>
                                </v-list-item-title>

                                <v-list-item-subtitle v-if="option.description" class="text-wrap mt-1">
                                    {{ option.description }}
                                </v-list-item-subtitle>

                                <div v-if="option.enumChoices" class="mt-2" @click.stop>
                                    <v-select :items="option.enumChoices" item-text="label" item-value="value"
                                        :value="option.defaultValue" label="Choose value to insert..." dense outlined
                                        hide-details @change="(val) => selectEnumOption(option, val)" />
                                </div>
                            </v-list-item-content>
                        </v-list-item>
                        <v-divider :key="`${option.id}-div`" />
                    </template>

                    <v-list-item v-if="filteredSchemaOptions.length === 0">
                        <v-list-item-content>
                            <v-list-item-subtitle class="text-center py-2">
                                No matching options available
                            </v-list-item-subtitle>
                        </v-list-item-content>
                    </v-list-item>
                </v-list>
            </v-card>
        </v-menu>

        <!-- 2. Dedicated Field Documentation Card -->
        <v-menu v-model="docsMenu.show" :position-x="docsMenu.x" :position-y="docsMenu.y" absolute offset-y
            :close-on-content-click="false" max-width="440">
            <v-card v-if="docsMenu.docs" width="420">
                <v-card-title
                    class="text-subtitle-2 py-2 px-3 blue lighten-5 blue--text text--darken-3 draggable-menu-header"
                    @mousedown="startDrag($event, 'docsMenu')">
                    <v-icon small color="blue darken-2" class="mr-2">mdi-information-outline</v-icon>
                    <span>{{ docsMenu.docs.title }}</span>
                    <v-spacer />
                    <v-chip v-if="docsMenu.docs.type" x-small outlined color="blue darken-2" class="mr-2">
                        {{ docsMenu.docs.type }}
                    </v-chip>
                    <v-btn icon x-small @mousedown.stop @click="docsMenu.show = false">
                        <v-icon small>mdi-close</v-icon>
                    </v-btn>
                </v-card-title>

                <v-divider />

                <v-card-text class="pt-3 pb-3 text-body-2 grey--text text--darken-3">
                    <div class="mb-2">
                        {{ docsMenu.docs.description }}
                    </div>

                    <div v-if="docsMenu.docs.defaultValue !== null" class="text-caption mt-2">
                        <strong>Default:</strong>
                        <code class="ml-1">{{ docsMenu.docs.defaultValue }}</code>
                    </div>

                    <div v-if="docsMenu.docs.pattern" class="text-caption mt-2">
                        <strong>Format Pattern:</strong>
                        <code class="ml-1">{{ docsMenu.docs.pattern }}</code>
                    </div>

                    <div v-if="docsMenu.docs.examples" class="text-caption mt-2">
                        <strong>Examples:</strong>
                        <div class="mt-1">
                            <v-chip v-for="ex in docsMenu.docs.examples" :key="ex" x-small class="mr-1 mb-1">
                                {{ ex }}
                            </v-chip>
                        </div>
                    </div>

                    <div v-if="docsMenu.docs.enumOptions" class="text-caption mt-2">
                        <strong>Allowed Values:</strong>
                        <v-simple-table dense class="mt-1">
                            <tbody>
                                <tr v-for="opt in docsMenu.docs.enumOptions" :key="opt.value">
                                    <td class="pl-0 pr-2 py-1"><code>{{ opt.value }}</code></td>
                                    <td class="px-0 py-1 text-caption">{{ opt.label }}</td>
                                </tr>
                            </tbody>
                        </v-simple-table>
                    </div>
                </v-card-text>
            </v-card>
        </v-menu>
    </div>
</template>


<script>
import JsonEditorVue from 'json-editor-vue'
import { createAjvValidator } from 'vanilla-jsoneditor'

function resolveExactNodeSchema(rootSchema, path) {
    let node = rootSchema

    for (let i = 0; i < path.length; i++) {
        const segment = path.at(i)
        if (!node) return null

        if (node.type === 'array' || node.items) {
            node = Array.isArray(node.items) ? node.items.at(segment) : node.items
        } else if (node.properties && segment in node.properties) {
            node = node.properties[segment]
        } else if (node.patternProperties) {
            const matchedPattern = Object.keys(node.patternProperties).find((pattern) =>
                new RegExp(pattern).test(String(segment))
            )
            node = matchedPattern ? node.patternProperties[matchedPattern] : null
        } else {
            return null
        }
    }

    return node
}

function resolveTargetSchema(rootSchema, path, rootData) {
    let node = rootSchema
    let data = rootData
    let targetPath = []

    for (let i = 0; i < path.length; i++) {
        const segment = path.at(i)
        let nextNode = null

        if (node?.type === 'array' || node?.items) {
            nextNode = Array.isArray(node.items) ? node.items.at(segment) : node.items
        } else if (node?.properties && segment in node.properties) {
            nextNode = node.properties[segment]
        } else if (node?.patternProperties) {
            const matchedPattern = Object.keys(node.patternProperties).find((pattern) =>
                new RegExp(pattern).test(String(segment))
            )
            if (matchedPattern) {
                nextNode = node.patternProperties[matchedPattern]
            }
        }

        if (!nextNode) break

        const isContainer =
            nextNode.type === 'object' ||
            nextNode.type === 'array' ||
            Boolean(nextNode.properties) ||
            Boolean(nextNode.items)

        if (isContainer) {
            node = nextNode
            data = data != null && typeof data === 'object' ? data[segment] : undefined
            targetPath = [...targetPath, segment]
        } else {
            break
        }
    }

    return {
        schemaNode: node,
        targetData: data,
        targetPath
    }
}

// Module-level Map tracking string-mode per instance to avoid Vue 2
// reserved-key lint errors for _-prefixed data keys.
const _stringModeInstances = new WeakMap();

function isStringMode(comp) {
    return _stringModeInstances.has(comp) && _stringModeInstances.get(comp)
}

function setStringMode(comp, on) {
    if (on) {
        _stringModeInstances.set(comp, true)
    } else {
        _stringModeInstances.delete(comp)
    }
}

function buildInitialValue(propDef) {
    if (propDef.default !== undefined) {
        return JSON.parse(JSON.stringify(propDef.default))
    }
    if (propDef.type === 'array') return []
    if (propDef.type === 'object') {
        const obj = {}
        const req = propDef.required || []
        req.forEach((reqKey) => {
            const childDef = propDef.properties?.[reqKey]
            if (childDef) {
                obj[reqKey] =
                    childDef.default !== undefined
                        ? JSON.parse(JSON.stringify(childDef.default))
                        : childDef.enum?.at(0) ?? ''
            }
        })
        return obj
    }
    return ''
}

function buildOptionsFromSchemaNode({ schemaNode, targetData, targetPath }) {
    if (!schemaNode) return []
    const options = []

    // CASE A: Array container
    if (schemaNode.type === 'array' || schemaNode.items) {
        const itemSchema = schemaNode.items || {}
        const existingItems = Array.isArray(targetData) ? targetData : []
        const isUnique = Boolean(schemaNode.uniqueItems)
        const suggestions = itemSchema.enum || itemSchema.examples || []
        const enumTitles = itemSchema.options?.enum_titles || []

        suggestions.forEach((val, idx) => {
            if (isUnique && existingItems.includes(val)) return
            options.push({
                id: `arr-${targetPath.join('.')}-${val}`,
                label: enumTitles.at(idx) || String(val),
                description: itemSchema.description || `Append "${val}" to ${targetPath.at(-1) || 'list'}`,
                path: targetPath,
                value: val,
                appendToArray: true
            })
        })

        // 2. Fallback if no enum/examples exist: offer a blank/default item
        if (options.length === 0) {
            const defaultItem =
                itemSchema.default !== undefined
                    ? JSON.parse(JSON.stringify(itemSchema.default))
                    : itemSchema.type === 'object'
                        ? {}
                        : itemSchema.options?.inputAttributes?.placeholder || ''

            options.push({
                id: `arr-${targetPath.join('.')}-new`,
                label: `+ Add ${itemSchema.title || 'Item'}`,
                description: itemSchema.description || 'Append a new entry',
                path: targetPath,
                value: defaultItem,
                appendToArray: true
            })
        }

        return options
    }

    // ============================================================
    // CASE B: Target is an OBJECT -> build options from `properties` & `patternProperties`
    // ============================================================
    const existingObj = targetData && typeof targetData === 'object' ? targetData : {}
    const requiredKeys = schemaNode.required || []

    // 1. Explicit `properties`
    if (schemaNode.properties) {
        Object.entries(schemaNode.properties).forEach(([propKey, propDef]) => {
            if (propKey in existingObj) return

            const isRequired = requiredKeys.includes(propKey)

            if (Array.isArray(propDef.enum)) {
                const enumTitles = propDef.options?.enum_titles || []
                const enumChoices = propDef.enum.map((enumVal, idx) => ({
                    value: enumVal,
                    label: enumTitles.at(idx) || String(enumVal)
                }))

                options.push({
                    id: `${targetPath.join('.')}-${propKey}`,
                    key: propKey,
                    title: propDef.title || propKey,
                    description: propDef.description,
                    required: isRequired,
                    path: [...targetPath, propKey],
                    defaultValue: propDef.default ?? propDef.enum.at(0),
                    enumChoices // <-- Signals the template to render a compact v-select!
                })
            } else {
                options.push({
                    id: `${targetPath.join('.')}-${propKey}`,
                    key: propKey,
                    title: propDef.title || propKey,
                    description: propDef.description,
                    required: isRequired,
                    path: [...targetPath, propKey],
                    value: buildInitialValue(propDef)
                })
            }
        })
    }

    // 2. Dynamic `patternProperties` (e.g., `@Template-Header`, `Static-Header`)
    if (schemaNode.patternProperties) {
        Object.entries(schemaNode.patternProperties).forEach(([pattern, patDef], idx) => {
            // Skip negative-lookahead catch-all patterns unless they have a title
            if (!patDef.title) return

            // Derive a clean starter key from the regex (e.g. "^@[A-Za-z0-9-]+$" -> "@X-Custom-Header")
            const prefixMatch = pattern.match(/^\^([@:])/)
            const prefix = prefixMatch ? prefixMatch[1] : ''
            const baseKey = `${prefix}X-Custom-Header`

            let uniqueKey = baseKey
            let counter = 2
            while (uniqueKey in existingObj) {
                uniqueKey = `${baseKey}-${counter++}`
            }

            const starterVal =
                patDef.default !== undefined
                    ? patDef.default
                    : patDef.examples?.[0] ?? (prefix === '@' ? '[[variable_name]]' : 'value')

            options.push({
                id: `pat-${targetPath.join('.')}-${idx}`,
                label: `+ ${patDef.title} (${uniqueKey})`,
                description: patDef.description,
                path: [...targetPath, uniqueKey],
                value: starterVal
            })
        })
    }

    return options
}
export default {
    name: 'SchemaJsonEditor',
    components: { JsonEditorVue },
    inheritAttrs: false,
    props: {
        value: {
            type: [Object, Array, String, Number, Boolean], // Allow null without Vue prop-type warnings
            default: null
        },
        nullAsEmptyObject: {
            type: Boolean,
            default: true // Automatically initializes null fields as {} when editing, or set false to preserve null until edited
        },
        schema: {
            type: Object,
            required: true
        },
        mode: {
            type: String,
            default: 'tree'
        },
        softValidation: {
            type: Boolean,
            default: true
        }
    },
    data() {
        return {
            dragState: {
                activeMenu: null,
                offsetX: 0,
                offsetY: 0
            },
            schemaMenu: {
                show: false,
                x: 0,
                y: 0,
                search: '',
                path: []
            },
            docsMenu: {
                show: false,
                x: 0,
                y: 0,
                docs: null
            }
        }
    },
    watch: {
        value: {
            handler(newVal) {
                setStringMode(this, typeof newVal === 'string')
            },
            immediate: true
        }
    },
    computed: {

        jsonEditor() {
            return this.$refs.editor?.jsonEditor
        },
        normalizedValue() {
            if (this.value === null || this.value === undefined) {
                if (!this.nullAsEmptyObject) return null
                return this.schema?.type === 'array' ? [] : {}
            }
            return this.value
        },
        schemaValidator() {
            if (!this.schema) return undefined

            const baseValidator = createAjvValidator({
                schema: this.schema,
                ajvOptions: { strict: false }
            })

            return (json) => {
                return baseValidator(json).map((err) => {
                    const node = resolveExactNodeSchema(this.schema, err.path || [])
                    const message = node?.description
                        ? `${node.title || err.path?.at(-1) || 'Field'}: ${node.description}`
                        : err.message

                    return {
                        ...err,
                        message,
                        severity: this.softValidation ? 'info' : err.severity
                    }
                })
            }
        },

        mergedValidator() {
            const extraValidator = this.$attrs.validator
            if (!this.schemaValidator) return extraValidator
            if (!extraValidator) return this.schemaValidator

            return (json) => [
                ...this.schemaValidator(json),
                ...(extraValidator(json) || [])
            ]
        },

        resolvedSchemaContext() {
            const liveJson = this.getLiveObject()
            return resolveTargetSchema(this.schema, this.schemaMenu.path || [], liveJson)
        },

        insertionMenuTitle() {
            const node = this.resolvedSchemaContext?.schemaNode
            const segment = this.resolvedSchemaContext?.targetPath?.at(-1)
            if (node?.title) return `Add to ${node.title}`
            if (segment) return `Add to "${segment}"`
            return 'Insert from Schema'
        },

        availableSchemaOptions() {
            return buildOptionsFromSchemaNode(this.resolvedSchemaContext)
        },

        filteredSchemaOptions() {
            const q = (this.schemaMenu.search || '').trim().toLowerCase()
            if (!q) return this.availableSchemaOptions

            return this.availableSchemaOptions.filter((opt) => {
                const matchesMain =
                    (opt.key || '').toLowerCase().includes(q) ||
                    (opt.title || '').toLowerCase().includes(q) ||
                    (opt.label || '').toLowerCase().includes(q) ||
                    (opt.description || '').toLowerCase().includes(q)

                const matchesEnum = (opt.enumChoices || []).some(
                    (c) =>
                        c.label.toLowerCase().includes(q) ||
                        String(c.value).toLowerCase().includes(q)
                )

                return matchesMain || matchesEnum
            })
        }
    },
    methods: {
        getLiveObject() {
            // Touch reactive `this.value` first so Vue tracks dependency updates
            const modelVal = this.value
            const content = this.$refs.editor?.jsonEditor?.get()

            if (content?.json && typeof content.json === 'object') {
                return content.json
            }
            if (typeof content?.text === 'string') {
                try {
                    return JSON.parse(content.text)
                } catch (e) {
                    // Ignore incomplete text mid-edit
                }
            }
            if (typeof modelVal === 'string') {
                try {
                    return JSON.parse(modelVal)
                } catch (e) {
                    return {}
                }
            }
            return modelVal || {}
        },

        handleRenderContextMenu(items, context) {
            const ctx = Array.isArray(items) ? context : items
            const defaultItems = Array.isArray(items) ? items : context
            const selection = ctx?.selection || {}
            const path = selection.path || selection.anchorPath || []

            const safeDefaultItems = defaultItems.filter(
                (item) => item.type !== 'dropdown-button'
            )

            const customButtons = [
                {
                    type: 'button',
                    text: '+ Insert from Schema...',
                    title: 'Add a valid property or item defined by the schema',
                    onClick: (event) => {
                        const rect = event?.target?.getBoundingClientRect?.()
                        this.docsMenu.show = false
                        this.schemaMenu = {
                            show: true,
                            x: event?.clientX ?? rect?.left ?? 200,
                            y: event?.clientY ?? rect?.bottom ?? 200,
                            search: '',
                            path
                        }
                    }
                }
            ]

            const nodeSchema = path.length > 0 ? resolveExactNodeSchema(this.schema, path) : null
            if (nodeSchema) {
                const keyName = String(path.at(-1))
                customButtons.push({
                    type: 'button',
                    text: `? About "${keyName}"...`,
                    title: 'View schema documentation, examples, and allowed values',
                    onClick: (event) => {
                        const rect = event?.target?.getBoundingClientRect?.()
                        const enumTitles = nodeSchema.options?.enum_titles || []

                        this.schemaMenu.show = false
                        this.docsMenu = {
                            show: true,
                            x: event?.clientX ?? rect?.left ?? 200,
                            y: event?.clientY ?? rect?.bottom ?? 200,
                            docs: {
                                key: keyName,
                                title: nodeSchema.title || keyName,
                                description: nodeSchema.description || 'No description available.',
                                type: nodeSchema.type || null,
                                pattern: nodeSchema.pattern || null,
                                defaultValue:
                                    nodeSchema.default !== undefined
                                        ? JSON.stringify(nodeSchema.default)
                                        : null,
                                examples: Array.isArray(nodeSchema.examples) ? nodeSchema.examples : null,
                                enumOptions: Array.isArray(nodeSchema.enum)
                                    ? nodeSchema.enum.map((val, idx) => ({
                                        value: val,
                                        label: enumTitles.at(idx) || String(val)
                                    }))
                                    : null
                            }
                        }
                    }
                })
            }

            return [
                ...customButtons,
                { type: 'separator' },
                ...safeDefaultItems
            ]
        },

        handleOptionRowClick(option) {
            if (option.enumChoices) {
                this.insertFieldAtPath(option.path, option.defaultValue, false)
                this.schemaMenu.show = false
                return
            }
            this.insertFieldAtPath(option.path, option.value, Boolean(option.appendToArray))
            this.schemaMenu.show = false
        },

        selectEnumOption(option, selectedValue) {
            this.insertFieldAtPath(option.path, selectedValue, false)
            this.schemaMenu.show = false
        },

        insertFieldAtPath(path, value, appendToArray = false) {
            const wrapper = this.$refs.editor
            const editor = wrapper?.jsonEditor
            const currentObj = JSON.parse(JSON.stringify(this.getLiveObject()))

            // Navigate to the parent container and set/append the target key
            let cursor = currentObj
            for (let i = 0; i < path.length - 1; i++) {
                const seg = path.at(i)
                if (cursor[seg] == null || typeof cursor[seg] !== 'object') {
                    cursor[seg] = {}
                }
                cursor = cursor[seg]
            }

            const lastKey = path.at(-1)
            if (appendToArray) {
                const arr = Array.isArray(cursor[lastKey]) ? cursor[lastKey] : []
                cursor[lastKey] = [...arr, value]
            } else {
                cursor[lastKey] = value
            }

            const isStringModel = isStringMode(this)
            const nextContent = isStringModel
                ? { text: JSON.stringify(currentObj, null, 2) }
                : { json: currentObj }

            if (editor) {
                editor.update(nextContent)
            }

            const nextModelValue = isStringModel ? nextContent.text : currentObj
            this.$emit('input', nextModelValue)
            this.$emit('update:modelValue', nextModelValue)
        },

        //Draggable menu things
        startDrag(event, menuKey) {
            // Only respond to primary (left) mouse button
            if (event.button !== 0) return

            const targetMenu = this[menuKey]
            if (!targetMenu) return

            this.dragState = {
                activeMenu: menuKey,
                offsetX: event.clientX - targetMenu.x,
                offsetY: event.clientY - targetMenu.y
            }

            window.addEventListener('mousemove', this.onDrag)
            window.addEventListener('mouseup', this.stopDrag)
        },

        onDrag(event) {
            const { activeMenu, offsetX, offsetY } = this.dragState
            if (!activeMenu || !this[activeMenu]) return

            // Clamp slightly inside the viewport so the header can't be dragged completely off-screen
            const maxX = Math.max(0, window.innerWidth - 120)
            const maxY = Math.max(0, window.innerHeight - 48)

            this[activeMenu].x = Math.min(Math.max(0, event.clientX - offsetX), maxX)
            this[activeMenu].y = Math.min(Math.max(0, event.clientY - offsetY), maxY)
        },

        stopDrag() {
            this.dragState.activeMenu = null
            window.removeEventListener('mousemove', this.onDrag)
            window.removeEventListener('mouseup', this.stopDrag)
        }

    },
    beforeDestroy() {
        this.stopDrag()
    },

}
</script>
<style scoped>
.draggable-menu-header {
    cursor: move;
    user-select: none;
}
</style>