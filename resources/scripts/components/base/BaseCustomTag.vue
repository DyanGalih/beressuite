<script>
import { h } from 'vue'

export default {
  props: {
    tag: {
      type: String,
      default: 'button',
    },
  },
  setup(props, { slots, attrs, emit }) {
    return () => h(`${props.tag}`, attrs, slots)
  },
}
</script>
