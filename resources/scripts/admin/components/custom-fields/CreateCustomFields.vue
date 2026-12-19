<template>
  <div
    v-if="
      store[storeProp] && store[storeProp].customFields.length > 0 && !isLoading
    "
  >
    <BaseInputGrid :layout="gridLayout">
      <SingleField
        v-for="(field, index) in store[storeProp].customFields"
        :key="field.id"
        :custom-field-scope="customFieldScope"
        :store="store"
        :store-prop="storeProp"
        :index="index"
        :field="field"
      />
    </BaseInputGrid>
  </div>
</template>

<script setup>
import moment from 'moment'
import lodash from 'lodash'
import { useCustomFieldStore } from '@/scripts/admin/stores/custom-field'
import { useDraftStore } from '@/scripts/stores/draft'
import { watch } from 'vue'
import SingleField from './CreateCustomFieldsSingle.vue'

const customFieldStore = useCustomFieldStore()
const draftStore = useDraftStore()

const props = defineProps({
  store: {
    type: Object,
    required: true,
  },
  storeProp: {
    type: String,
    required: true,
  },
  isEdit: {
    type: Boolean,
    default: false,
  },
  type: {
    type: String,
    default: null,
  },
  gridLayout: {
    type: String,
    default: 'two-column',
  },
  isLoading: {
    type: Boolean,
    default: null,
  },
  customFieldScope: {
    type: String,
    required: true,
  },
})

getInitialCustomFields()

function mergeExistingValues() {
  if (props.isEdit) {
    const mergedFields = props.store[props.storeProp].customFields.map(
      (customField) => {
        const field = props.store[props.storeProp].fields.find(
          (item) => item.custom_field_id === customField.id,
        )
        if (!field) return customField

        let value = field.default_answer
        if (value && field.custom_field.type === 'DateTime') {
          value = moment(field.default_answer, 'YYYY-MM-DD HH:mm:ss').format(
            'YYYY-MM-DD HH:mm',
          )
        }

        return {
          ...field,
          id: field.custom_field_id,
          value,
          label: field.custom_field.label,
          options: field.custom_field.options,
          is_required: field.custom_field.is_required,
          placeholder: field.custom_field.placeholder,
          order: field.custom_field.order,
        }
      },
    )
    props.store.updateFormData(props.storeProp, { customFields: mergedFields })
  }
}

async function getInitialCustomFields() {
  const res = await customFieldStore.fetchCustomFields({
    type: props.type,
    all: true,
  })

  let data = res.data.data

  // This fetch resolves independently of the form's own initial settings, so it
  // can land either before or after a draft is restored. Rebuilding every row
  // from default_answer here silently discarded values the user had already
  // entered, so carry any existing value forward and fall back to the default
  // only for rows the user has not touched.
  // A row must only count as answered when it actually holds a value. JSON
  // drops undefined properties entirely, so a restored row can arrive with no
  // value key at all; treating that as a user choice would blank a field that
  // should show its default. An explicit empty string is kept, since clearing a
  // field is a deliberate answer rather than an absence of one.
  const existingValues = new Map(
    (props.store[props.storeProp].customFields || [])
      .filter((field) => field.value !== undefined && field.value !== null)
      .map((field) => [field.id, field.value])
  )

  data = data.map((d) => ({
    ...d,
    value: existingValues.has(d.id)
      ? existingValues.get(d.id)
      : d.default_answer,
  }))

  props.store.updateFormData(props.storeProp, {
    customFields: lodash.sortBy(data, (_cf) => _cf.order),
  })

  mergeExistingValues()
}

watch(
  () => props.store[props.storeProp].fields,
  (val) => {
    // A draft restore assigns fields and has already applied the user's own
    // answers; re-merging here would overwrite them with the server originals.
    if (draftStore.isRestoring) {
      return
    }

    mergeExistingValues()
  }
)
</script>
