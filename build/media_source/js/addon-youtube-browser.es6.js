/**
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 * @description YouTube Video Browser for Proclaim Media Files
 */
(() => {
    'use strict';

    // Local helper: Joomla.Text._() returns the raw key string when a key
    // is unregistered (truthy), so `Joomla.Text._('K') || 'fallback'` never
    // fires the fallback. Compare against the key itself to detect misses.
    const t = (key, fallback) => {
        const v = Joomla.Text._(key);
        return v === key ? fallback : v;
    };


    window.Proclaim = window.Proclaim || {};

    window.Proclaim.YoutubeBrowser = {
        modal: null,
        serverId: null,
        currentPageToken: '',
        searchQuery: '',
        selectedPlaylist: '',
        filterType: 'all', // all, live, upcoming, completed
        playlists: [],
        processedVideoIds: new Set(), // Track processed video IDs to prevent duplicates
        scopeChannel: true,
        phraseMatch: false,

        init() {
            this.createModal();
            this.bindEvents();
        },

        createModal() {
            if (document.getElementById('youtubeBrowserModal')) {
                return;
            }

            const modalHtml = '<div class="modal fade" id="youtubeBrowserModal" tabindex="-1" aria-labelledby="youtubeBrowserModalLabel">'
                + '<div class="modal-dialog modal-xl modal-dialog-scrollable">'
                + '<div class="modal-content">'
                + '<div class="modal-header">'
                + '<h5 class="modal-title" id="youtubeBrowserModalLabel"><span class="icon-youtube"></span> Browse YouTube Videos</h5>'
                + '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>'
                + '</div>'
                + '<div class="modal-body">'
                + '<div class="youtube-filters-container mb-3">'
                + '<div class="row g-2">'
                + '<div class="col-md-4">'
                + '<select id="youtubeFilterType" class="form-select">'
                + '<option value="all">All Videos</option>'
                + '<option value="live">Live Now</option>'
                + '<option value="upcoming">Upcoming Live</option>'
                + '<option value="completed">Past Live Streams</option>'
                + '</select>'
                + '</div>'
                + '<div class="col-md-4">'
                + '<select id="youtubePlaylistSelect" class="form-select">'
                + '<option value="">All Uploads</option>'
                + '</select>'
                + '</div>'
                + '<div class="col-md-4">'
                + '<div class="input-group">'
                + '<input type="text" id="youtubeSearchInput" class="form-control" placeholder="Search videos..." aria-label="Search videos">'
                + '<button class="btn btn-outline-secondary" type="button" id="youtubeSearchBtn"><span class="icon-search"></span></button>'
                + '</div>'
                + '</div>'
                + '</div>'
                + '<div class="mt-2 d-flex align-items-center gap-3">'
                + '<button class="btn btn-sm btn-outline-secondary" type="button" id="youtubeResetBtn"><span class="icon-refresh"></span> Reset Filters</button>'
                + '<div class="form-check form-check-inline mb-0">'
                + '<input class="form-check-input" type="checkbox" id="youtubeScopeChannel" checked>'
                + '<label class="form-check-label" for="youtubeScopeChannel">Channel Only</label>'
                + '</div>'
                + '<div class="form-check form-check-inline mb-0">'
                + '<input class="form-check-input" type="checkbox" id="youtubePhraseMatch">'
                + '<label class="form-check-label" for="youtubePhraseMatch">Exact Phrase</label>'
                + '</div>'
                + '</div>'
                + '</div>'
                + '<div id="youtubeVideoGrid" class="row row-cols-1 row-cols-md-3 g-4"></div>'
                + '<div id="youtubeLoading" class="text-center py-4" style="display: none;">'
                + '<div class="spinner-border text-primary" role="status"><span class="visually-hidden">Loading...</span></div>'
                + '<p class="mt-2">Loading videos...</p>'
                + '</div>'
                + '<div id="youtubeError" class="alert alert-danger" style="display: none;"></div>'
                + '<div id="youtubeNoResults" class="alert alert-info" style="display: none;">No videos found.</div>'
                + '</div>'
                + '<div class="modal-footer">'
                + '<div class="youtube-pagination me-auto">'
                + '<button type="button" class="btn btn-secondary" id="youtubePrevBtn" disabled><span class="icon-arrow-left"></span> Previous</button>'
                + '<button type="button" class="btn btn-secondary" id="youtubeNextBtn" disabled>Next <span class="icon-arrow-right"></span></button>'
                + '</div>'
                + '<button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>'
                + '</div>'
                + '</div>'
                + '</div>'
                + '</div>';

            document.body.insertAdjacentHTML('beforeend', modalHtml);

            // Add event listener for modal hidden event to clean up backdrop
            const modalEl = document.getElementById('youtubeBrowserModal');
            modalEl.addEventListener('hidden.bs.modal', () => {
                // Ensure backdrop is removed
                const backdrops = document.querySelectorAll('.modal-backdrop');
                backdrops.forEach((backdrop) => {
                    backdrop.remove();
                });
                document.body.classList.remove('modal-open');
                document.body.style.overflow = '';
                document.body.style.paddingRight = '';
            });
        },

        bindEvents() {
            const self = this;

            const searchBtn = document.getElementById('youtubeSearchBtn');
            if (searchBtn) {
                // Remove existing listeners to prevent duplicates (though cloning is safer)
                const newSearchBtn = searchBtn.cloneNode(true);
                searchBtn.parentNode.replaceChild(newSearchBtn, searchBtn);

                newSearchBtn.addEventListener('click', () => {
                    self.searchQuery = document.getElementById('youtubeSearchInput').value;
                    self.currentPageToken = '';
                    self.loadVideos();
                });
            }

            const searchInput = document.getElementById('youtubeSearchInput');
            if (searchInput) {
                const newSearchInput = searchInput.cloneNode(true);
                searchInput.parentNode.replaceChild(newSearchInput, searchInput);

                newSearchInput.addEventListener('keypress', function handleKeypress(e) {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        self.searchQuery = this.value;
                        self.currentPageToken = '';
                        self.loadVideos();
                    }
                });
            }

            // Filter type change
            const filterType = document.getElementById('youtubeFilterType');
            if (filterType) {
                const newFilterType = filterType.cloneNode(true);
                filterType.parentNode.replaceChild(newFilterType, filterType);

                newFilterType.addEventListener('change', function handleChange() {
                    self.filterType = this.value;
                    self.currentPageToken = '';
                    self.loadVideos();
                });
            }

            // Playlist selection change
            const playlistSelect = document.getElementById('youtubePlaylistSelect');
            if (playlistSelect) {
                const newPlaylistSelect = playlistSelect.cloneNode(true);
                playlistSelect.parentNode.replaceChild(newPlaylistSelect, playlistSelect);

                newPlaylistSelect.addEventListener('change', function handlePlaylistChange() {
                    self.selectedPlaylist = this.value;
                    self.currentPageToken = '';
                    self.loadVideos();
                });
            }

            // Scope channel checkbox
            const scopeChannel = document.getElementById('youtubeScopeChannel');
            if (scopeChannel) {
                const newScopeChannel = scopeChannel.cloneNode(true);
                scopeChannel.parentNode.replaceChild(newScopeChannel, scopeChannel);

                newScopeChannel.addEventListener('change', function handleScopeChange() {
                    self.scopeChannel = this.checked;
                    self.currentPageToken = '';
                    self.loadVideos();
                });
            }

            // Phrase match checkbox
            const phraseMatch = document.getElementById('youtubePhraseMatch');
            if (phraseMatch) {
                const newPhraseMatch = phraseMatch.cloneNode(true);
                phraseMatch.parentNode.replaceChild(newPhraseMatch, phraseMatch);

                newPhraseMatch.addEventListener('change', function handlePhraseChange() {
                    self.phraseMatch = this.checked;
                    self.currentPageToken = '';
                    self.loadVideos();
                });
            }

            const resetBtn = document.getElementById('youtubeResetBtn');
            if (resetBtn) {
                const newResetBtn = resetBtn.cloneNode(true);
                resetBtn.parentNode.replaceChild(newResetBtn, resetBtn);

                newResetBtn.addEventListener('click', () => {
                    document.getElementById('youtubeSearchInput').value = '';
                    document.getElementById('youtubeFilterType').value = 'all';
                    document.getElementById('youtubePlaylistSelect').value = '';
                    document.getElementById('youtubeScopeChannel').checked = true;
                    document.getElementById('youtubePhraseMatch').checked = false;
                    self.searchQuery = '';
                    self.filterType = 'all';
                    self.selectedPlaylist = '';
                    self.scopeChannel = true;
                    self.phraseMatch = false;
                    self.currentPageToken = '';
                    self.loadVideos();
                });
            }

            const prevBtn = document.getElementById('youtubePrevBtn');
            if (prevBtn) {
                const newPrevBtn = prevBtn.cloneNode(true);
                prevBtn.parentNode.replaceChild(newPrevBtn, prevBtn);

                newPrevBtn.addEventListener('click', function handlePrevClick() {
                    if (this.dataset.pageToken) {
                        self.currentPageToken = this.dataset.pageToken;
                        self.loadVideos();
                    }
                });
            }

            const nextBtn = document.getElementById('youtubeNextBtn');
            if (nextBtn) {
                const newNextBtn = nextBtn.cloneNode(true);
                nextBtn.parentNode.replaceChild(newNextBtn, nextBtn);

                newNextBtn.addEventListener('click', function () {
                    if (this.dataset.pageToken) {
                        self.currentPageToken = this.dataset.pageToken;
                        self.loadVideos();
                    }
                });
            }
        },

        async open() {
            const serverField = document.querySelector('[name="jform[server_id]"]');
            if (serverField) {
                this.serverId = serverField.value;
            }

            if (!this.serverId) {
                await window.cwmAlert('Please select a server first.');
                return;
            }

            this.init();

            // Get study title for auto-search
            // ⚠️ Joomla 5's ModalSelectField puts the readable title in the input
            // carrying the field's own id (class js-input-title) and the numeric
            // value in `<id>_id`. The `<id>_name` read here before is the Joomla
            // 3/4 modal_article convention and no longer exists, so this silently
            // found nothing and the search box opened empty.
            const studyTitleField = (document.querySelector('#jform_study_id.js-input-title')
                || document.getElementById('jform_study_id'));
            if (studyTitleField && studyTitleField.value) {
                const studyTitle = studyTitleField.value;
                // Skip if it's the placeholder text
                if (studyTitle.indexOf('Select') === -1 && studyTitle.indexOf('select') === -1) {
                    this.searchQuery = studyTitle;
                    const searchInput = document.getElementById('youtubeSearchInput');
                    if (searchInput) {
                        searchInput.value = studyTitle;
                    }
                }
            }

            const modalEl = document.getElementById('youtubeBrowserModal');
            if (modalEl && typeof bootstrap !== 'undefined') {
                this.modal = new bootstrap.Modal(modalEl);
                this.modal.show();
                this.loadPlaylists();
                this.loadVideos();
            }
        },

        loadPlaylists() {
            const self = this;
            const playlistSelect = document.getElementById('youtubePlaylistSelect');

            if (!playlistSelect) {
                return;
            }

            let url = 'index.php?option=com_proclaim&task=cwmmediafile.xhr&type=youtube&handler=fetchChannelPlaylists';
            url += `&server_id=${this.serverId}`;
            url += `&${Joomla.getOptions('csrf.token')}=1`;

            fetch(url)
                .then((response) => {
                    if (response.status === 403 || response.status === 401) {
                        const expiredMsg = t('JLIB_ENVIRONMENT_SESSION_EXPIRED', 'Your session has expired. Please log in again.');
                        Joomla.renderMessages({ error: [expiredMsg] });
                        setTimeout(() => { window.location.reload(); }, 3000);
                        throw new Error('Session expired');
                    }
                    return response.json();
                })
                .then((data) => {
                    if (data.success && data.playlists) {
                        self.playlists = data.playlists;
                        // Clear existing options except first
                        while (playlistSelect.options.length > 1) {
                            playlistSelect.remove(1);
                        }
                        // Add playlist options
                        data.playlists.forEach((playlist) => {
                            const option = document.createElement('option');
                            option.value = playlist.playlistId;
                            option.textContent = playlist.title;
                            playlistSelect.appendChild(option);
                        });
                    }
                })
                .catch((err) => {
                    console.error('Failed to load playlists:', err);
                });
        },

        loadVideos() {
            const self = this;
            const grid = document.getElementById('youtubeVideoGrid');
            const loading = document.getElementById('youtubeLoading');
            const error = document.getElementById('youtubeError');
            const noResults = document.getElementById('youtubeNoResults');
            const prevBtn = document.getElementById('youtubePrevBtn');
            const nextBtn = document.getElementById('youtubeNextBtn');

            grid.innerHTML = '';
            loading.style.display = 'block';
            error.style.display = 'none';
            noResults.style.display = 'none';

            // Reset processed video IDs for new search
            this.processedVideoIds.clear();

            // Determine which handler to use based on filters
            let handler;
            if (this.searchQuery) {
                handler = 'searchChannelVideos';
            } else if (this.filterType !== 'all') {
                handler = 'fetchLiveVideos';
            } else if (this.selectedPlaylist) {
                handler = 'fetchPlaylistVideos';
            } else {
                handler = 'fetchChannelVideos';
            }

            let url = `index.php?option=com_proclaim&task=cwmmediafile.xhr&type=youtube&handler=${handler}`;
            url += `&server_id=${this.serverId}`;
            url += `&${Joomla.getOptions('csrf.token')}=1`;

            if (this.currentPageToken) {
                url += `&page_token=${encodeURIComponent(this.currentPageToken)}`;
            }

            if (this.searchQuery) {
                url += `&query=${encodeURIComponent(this.searchQuery)}`;
                url += `&scope_channel=${this.scopeChannel ? 1 : 0}`;
                url += `&phrase_match=${this.phraseMatch ? 1 : 0}`;
            }

            // Add filter type for live videos
            if (this.filterType !== 'all') {
                url += `&event_type=${encodeURIComponent(this.filterType)}`;
            }

            // Add playlist ID if selected
            if (this.selectedPlaylist && handler === 'fetchPlaylistVideos') {
                url += `&playlist_id=${encodeURIComponent(this.selectedPlaylist)}`;
            }

            fetch(url)
                .then((response) => {
                    if (response.status === 403 || response.status === 401) {
                        const expiredMsg = t('JLIB_ENVIRONMENT_SESSION_EXPIRED', 'Your session has expired. Please log in again.');
                        Joomla.renderMessages({ error: [expiredMsg] });
                        setTimeout(() => { window.location.reload(); }, 3000);
                        throw new Error('Session expired');
                    }
                    return response.json();
                })
                .then((data) => {
                    loading.style.display = 'none';

                    if (!data.success) {
                        error.textContent = data.error || 'Failed to load videos';
                        error.style.display = 'block';
                        return;
                    }

                    if (!data.videos || data.videos.length === 0) {
                        noResults.style.display = 'block';
                        return;
                    }

                    self.renderVideos(data.videos);

                    prevBtn.disabled = !data.prevPageToken;
                    prevBtn.dataset.pageToken = data.prevPageToken || '';
                    nextBtn.disabled = !data.nextPageToken;
                    nextBtn.dataset.pageToken = data.nextPageToken || '';
                })
                .catch((err) => {
                    loading.style.display = 'none';
                    error.textContent = `Error: ${err.message}`;
                    error.style.display = 'block';
                });
        },

        renderVideos(videos) {
            const grid = document.getElementById('youtubeVideoGrid');
            const self = this;

            videos.forEach((video) => {
                // Check for duplicates
                if (self.processedVideoIds.has(video.videoId)) {
                    return;
                }
                self.processedVideoIds.add(video.videoId);

                const card = document.createElement('div');
                card.className = 'col';

                const cardEl = document.createElement('div');
                cardEl.className = 'card h-100 youtube-video-card';
                cardEl.dataset.videoId = String(video.videoId || '');
                cardEl.dataset.title = String(video.title || '');
                cardEl.dataset.thumbnail = self.safeUrl(video.thumbnail);

                const imageWrap = document.createElement('div');
                imageWrap.className = 'position-relative';

                const img = document.createElement('img');
                img.className = 'card-img-top';
                img.alt = String(video.title || '');
                img.src = self.safeUrl(video.thumbnail);
                imageWrap.appendChild(img);

                if (video.liveBadge) {
                    const badge = document.createElement('span');
                    badge.className = 'position-absolute top-0 start-0 badge m-2 '
                        + (video.liveBadge === 'LIVE' ? 'bg-danger' : 'bg-warning text-dark');
                    badge.textContent = String(video.liveBadge);
                    imageWrap.appendChild(badge);
                }

                const body = document.createElement('div');
                body.className = 'card-body';

                const heading = document.createElement('h6');
                heading.className = 'card-title';
                heading.textContent = String(video.title || '');

                const date = document.createElement('p');
                date.className = 'card-text small text-muted';
                date.textContent = self.formatDate(video.publishedAt);
                body.append(heading, date);

                const footer = document.createElement('div');
                footer.className = 'card-footer';
                footer.innerHTML = '<button type="button" class="btn btn-primary btn-sm w-100 select-video-btn">'
                    + '<span class="icon-checkmark"></span> Select</button>';

                cardEl.append(imageWrap, body, footer);
                card.appendChild(cardEl);

                const selectBtn = card.querySelector('.select-video-btn');
                selectBtn.addEventListener('click', function () {
                    const clicked = this.closest('.youtube-video-card');
                    self.selectVideo(
                        clicked.dataset.videoId,
                        clicked.dataset.title,
                        clicked.dataset.thumbnail,
                    );
                });

                grid.appendChild(card);
            });
        },

        selectVideo(videoId, title, thumbnail) {
            void thumbnail; // Parameter kept for API consistency with callers
            const filenameField = document.querySelector('[name="jform[params][filename]"]');
            if (filenameField) {
                filenameField.value = `https://www.youtube.com/watch?v=${encodeURIComponent(videoId)}`;
            }

            if (this.modal) {
                this.modal.hide();
            }

            if (Joomla.renderMessages) {
                Joomla.renderMessages({
                    success: [`Video "${this.escapeHtml(title)}" selected successfully.`],
                });
            }
        },

        escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        },

        /**
         * Return the URL only when it is plain http(s); anything else becomes ''.
         *
         * @param {*} url  Value received from the server
         * @returns {string}
         */
        safeUrl(url) {
            const value = String(url || '');

            return /^https?:\/\//i.test(value) ? value : '';
        },

        formatDate(dateString) {
            if (!dateString) {
                return '';
            }
            const date = new Date(dateString);
            return date.toLocaleDateString();
        },
    };

    document.addEventListener('DOMContentLoaded', () => {
        const browseBtn = document.getElementById('youtube-browse-btn');
        if (browseBtn) {
            // Use cloneNode to remove existing listeners to prevent duplicates
            const newBrowseBtn = browseBtn.cloneNode(true);
            browseBtn.parentNode.replaceChild(newBrowseBtn, browseBtn);

            newBrowseBtn.addEventListener('click', () => {
                Proclaim.YoutubeBrowser.open();
            });
        }
    });
})();
