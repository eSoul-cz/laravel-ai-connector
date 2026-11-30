<Link
    v-if="$page.props.aiConnector"
    :href="($page.props.aiConnector as { url: string }).url"
    class="block rounded-sm px-2 py-1.5 text-sm hover:bg-accent focus-visible:bg-accent focus-visible:outline-none"
    @click="open = false"
>
    {{ ($page.props.aiConnector as { label: string }).label }}
</Link>
