{{-- Keeps a list page (unlocks, camera) current: asks the page's own address for the latest items as JSON --}}
@push('scripts')
<script>
function facultyFeed(url, initialItems) {
    return {
        items: initialItems,
        sessionExpired: false,
        busy: false,
        timer: null,

        init() {
            this.schedule();
            // Don't keep polling from a background tab; catch up when it's shown again
            document.addEventListener('visibilitychange', () => { if (!document.hidden) this.refresh(); });
        },

        schedule() {
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.refresh(), 3000);
        },

        async refresh() {
            clearTimeout(this.timer);
            if (this.busy || document.hidden || this.sessionExpired) return;
            this.busy = true;
            try {
                const r = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' });
                if (r.redirected || [401, 403, 419].includes(r.status)) this.sessionExpired = true;
                else if (r.ok) this.items = (await r.json()).items;
            } catch (e) {
                /* keep the last list on a transient network drop */
            } finally {
                this.busy = false;
                this.schedule();
            }
        },
    };
}
</script>
@endpush
