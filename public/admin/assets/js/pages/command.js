/**
 * QuickSite Admin - Command List Page
 * 
 * Search and filter functionality for the command list.
 * Permission-aware: the page draws the commands the person may not run hidden (command.php), and a
 * search with few results shows them greyed.
 * 
 * @module pages/command
 * @requires QuickSiteAdmin
 */

(function() {
    'use strict';

    /**
     * Initialize command search and filtering
     */
    function initCommandSearch() {
        const searchInput = document.getElementById('command-search');
        const categories = document.querySelectorAll('.admin-category');
        
        if (!searchInput || !categories.length) return;
        
        let openBeforeSearch = null;
        searchInput.addEventListener('input', function() {
            const query = this.value.toLowerCase().trim();
            if (query && !openBeforeSearch) {
                openBeforeSearch = new Set(Array.from(categories).filter(category =>
                    category.classList.contains('admin-category--open')));
            }
            let totalVisible = 0;
            
            categories.forEach(category => {
                const commands = category.querySelectorAll('.admin-command-link');
                let visibleCount = 0;
                let runnableCount = 0;
                
                commands.forEach(link => {
                    const commandName = link.dataset.command.toLowerCase();
                    const matches = !query || commandName.includes(query);
                    const hasPermission = QuickSiteAdmin.hasPermission(link.dataset.command);
                    
                    // Reset what an earlier search set
                    link.classList.remove('admin-disabled-permission');
                    link.removeAttribute('title');
                    link.toggleAttribute('data-not-allowed', !hasPermission);
                    if (!hasPermission) link.setAttribute('aria-hidden', 'true');
                    else runnableCount++;
                    
                    if (!matches) {
                        link.style.display = 'none';
                    } else if (!hasPermission) {
                        // Will decide visibility after counting
                        link.style.display = '';
                    } else {
                        link.style.display = '';
                        visibleCount++;
                    }
                });
                
                totalVisible += visibleCount;
                
                // Show/hide category based on matches
                category.toggleAttribute('data-not-allowed', runnableCount === 0);
                if (runnableCount === 0) category.setAttribute('aria-hidden', 'true');
                else category.removeAttribute('aria-hidden');
                category.style.display = query && visibleCount === 0 ? 'none' : '';
                
                // Update count
                const countEl = category.querySelector('.admin-category__count');
                if (countEl) {
                    countEl.textContent = visibleCount;
                }
                
                // Open category if there's a search query and matches
                if (query || openBeforeSearch) {
                    category.classList.toggle('admin-category--open',
                        query ? visibleCount > 0 : openBeforeSearch.has(category));
                }
            });
            
            if (!query) openBeforeSearch = null;

            // If search has ≤3 results, show hidden items as disabled
            if (query && totalVisible <= 3) {
                showDisabledCommands(categories, query);
            }
        });
    }

    /**
     * Show commands without permission as greyed links when few results: each says why in its
     * bubble, and opens the command's page, which documents it and says the same where the form
     * would be.
     */
    function showDisabledCommands(categories, query) {
        categories.forEach(category => {
            const hiddenCommands = category.querySelectorAll('.admin-command-link[data-not-allowed]');
            let matched = false;
            hiddenCommands.forEach(link => {
                const commandName = link.dataset.command.toLowerCase();
                if (commandName.includes(query)) {
                    matched = true;
                    // Show as disabled instead of hidden
                    link.removeAttribute('data-not-allowed');
                    link.classList.add('admin-disabled-permission');
                    link.removeAttribute('aria-hidden');
                    link.title = QSPanelWords.t('commands.notPermittedHint');
                    link.style.display = '';
                }
            });
            
            if (matched) {
                category.removeAttribute('data-not-allowed');
                category.removeAttribute('aria-hidden');
                category.style.display = '';
                category.classList.add('admin-category--open');
            }
        });
    }

    // Initialize when DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => {
            initCommandSearch();
        });
    } else {
        initCommandSearch();
    }

})();
