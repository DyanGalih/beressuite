import invoiceItemStub from './invoice-item'
import taxStub from './tax'
import createUuid from '@/scripts/helpers/uuid'

export default function () {
  return {
    id: null,
    invoice_number: '',
    use_custom_number: false,
    customer: null,
    customer_id: null,
    template_name: null,
    invoice_date: '',
    due_date: '',
    notes: '',
    discount: 0,
    discount_type: 'fixed',
    discount_val: 0,
    reference_number: null,
    tax: 0,
    sub_total: 0,
    total: 0,
    tax_per_item: null,
    sales_tax_type: null,
    sales_tax_address_type: null,
    discount_per_item: null,
    taxes: [],
    items: [
      {
        ...invoiceItemStub,
        id: createUuid(),
        taxes: [{ ...taxStub, id: createUuid() }],
      },
    ],
    customFields: [],
    fields: [],
    selectedNote: null,
    selectedCurrency: '',
  }
}
