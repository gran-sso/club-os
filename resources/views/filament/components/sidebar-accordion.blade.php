<script>
(() => {
    const syncAccordionOnLoad = (sidebarStore) => {
        if (!sidebarStore) return;
        const groups = Array.from(document.querySelectorAll('.fi-main-sidebar .fi-sidebar-group[data-group-label]'));
        if (groups.length === 0) return;

        const allLabels = groups
            .map((el) => el.dataset.groupLabel)
            .filter((label) => typeof label === 'string' && label.length > 0);

        const activeGroup = groups.find(
            (el) => el.classList.contains('fi-active') || el.querySelector('.fi-sidebar-item.fi-active')
        );

        if (activeGroup && activeGroup.dataset.groupLabel) {
            const activeLabel = activeGroup.dataset.groupLabel;
            sidebarStore.collapsedGroups = allLabels.filter((l) => l !== activeLabel);
        } else {
            const openLabels = allLabels.filter((l) => !sidebarStore.groupIsCollapsed(l));
            if (openLabels.length > 1) {
                const keep = openLabels[0];
                sidebarStore.collapsedGroups = allLabels.filter((l) => l !== keep);
            }
        }
    };

    const installAccordion = () => {
        if (!window.Alpine || typeof window.Alpine.store !== 'function') return;
        const sidebarStore = window.Alpine.store('sidebar');
        if (!sidebarStore) return;

        if (!sidebarStore.__clubAccordionPatched) {
            sidebarStore.__clubAccordionPatched = true;
            const originalToggle = sidebarStore.toggleCollapsedGroup.bind(sidebarStore);

            sidebarStore.toggleCollapsedGroup = function (label) {
                const wasCollapsed = this.groupIsCollapsed(label);
                if (!wasCollapsed) {
                    originalToggle(label);
                    return;
                }

                const groups = Array.from(document.querySelectorAll('.fi-main-sidebar .fi-sidebar-group[data-group-label]'));
                const allLabels = groups
                    .map((el) => el.dataset.groupLabel)
                    .filter((l) => typeof l === 'string' && l.length > 0);

                this.collapsedGroups = allLabels.filter((l) => l !== label);
            };
        }

        syncAccordionOnLoad(sidebarStore);
    };

    document.addEventListener('alpine:init', () => {
        setTimeout(installAccordion, 0);
    });
    document.addEventListener('DOMContentLoaded', () => {
        setTimeout(installAccordion, 0);
    });
    document.addEventListener('livewire:navigated', () => {
        setTimeout(installAccordion, 0);
    });
})();
</script>
