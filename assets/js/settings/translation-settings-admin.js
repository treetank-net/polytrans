(function ($) {
    $(function () {
        // Tab functionality
        function initTabs() {
            $('.nav-tab').on('click', function (e) {
                e.preventDefault();

                // Remove active class from all tabs and content
                $('.nav-tab').removeClass('nav-tab-active');
                $('.tab-content').removeClass('active').hide();

                // Add active class to clicked tab
                $(this).addClass('nav-tab-active');

                // Show corresponding content
                var targetId = $(this).attr('href');
                $(targetId).addClass('active').show();

                // Trigger Language Paths filtering when switching to Language Paths tab
                if (targetId === '#language-paths-settings') {
                    if (window.PolyTransLanguagePaths && window.PolyTransLanguagePaths.updateLanguagePairVisibility) {
                        window.PolyTransLanguagePaths.updateLanguagePairVisibility();
                    }
                    // Load assistants when Language Paths tab is shown
                    if (window.PolyTransAssistants && window.PolyTransAssistants.loadAssistants) {
                        window.PolyTransAssistants.loadAssistants();
                    }
                }

                // Store active tab in localStorage
                try {
                    localStorage.setItem('polytrans-active-tab', targetId);
                } catch (e) { }
            });

            // Restore active tab from localStorage
            try {
                var activeTab = localStorage.getItem('polytrans-active-tab');
                // Only a plain #id: $() would turn any other stored string into markup.
                if (activeTab && /^#[A-Za-z0-9_-]+$/.test(activeTab) && $(activeTab).length) {
                    $('.nav-tab[href="' + activeTab + '"]').trigger('click');
                }
            } catch (e) { }
        }

        function updateLangConfigVisibility() {
            var allowed = [];
            $('input[name="allowed_targets[]"]:checked').each(function () {
                allowed.push($(this).val());
            });
            $('#translation-settings-table tbody tr').each(function () {
                var lang = $(this).data('lang');
                if (allowed.indexOf(lang) !== -1) {
                    $(this).show();
                } else {
                    $(this).hide();
                }
            });
        }

        // Add data-lang to each row for easy lookup (use value from input[name^='status'] for robustness)
        $('#translation-settings-table tbody tr').each(function () {
            var lang = $(this).find('select[name^="status["]').attr('name');
            if (lang) {
                lang = lang.match(/status\[(.+)\]/);
                if (lang && lang[1]) {
                    $(this).attr('data-lang', lang[1]);
                }
            }
        });

        $('input[name="allowed_targets[]"]').on('change', function () {
            updateLangConfigVisibility();
            // Trigger Language Paths filtering
            if (window.PolyTransLanguagePaths && window.PolyTransLanguagePaths.updateLanguagePairVisibility) {
                window.PolyTransLanguagePaths.updateLanguagePairVisibility();
            }
        });

        $('input[name="allowed_sources[]"]').on('change', function () {
            // Trigger Language Paths filtering
            if (window.PolyTransLanguagePaths && window.PolyTransLanguagePaths.updateLanguagePairVisibility) {
                window.PolyTransLanguagePaths.updateLanguagePairVisibility();
            }
        });

        updateLangConfigVisibility();

        // Language Paths filtering based on path rules
        window.PolyTransLanguagePaths = {
            updateLanguagePairVisibility: function () {
                // Only run if we're on Language Paths tab
                if (!$('#language-paths-settings').is(':visible')) {
                    return;
                }

                // 1. Get allowed source/target languages
                var allowedSources = [];
                var allowedTargets = [];
                $('input[name="allowed_sources[]"]:checked').each(function () {
                    allowedSources.push($(this).val());
                });
                $('input[name="allowed_targets[]"]:checked').each(function () {
                    allowedTargets.push($(this).val());
                });

                // If no allowed sources/targets, show all pairs (fallback)
                if (allowedSources.length === 0 || allowedTargets.length === 0) {
                    $('.language-pair-row').show();
                    $('.no-pairs-message').remove();
                    return;
                }

                // 2. Get all rules from the DOM
                var rules = [];
                $('#path-rules-container .path-rule-row, #path-rules-table .path-rule-row').each(function (i) {
                    var $rule = $(this);
                    var source = $rule.find('.path-rule-source').val();
                    var target = $rule.find('.path-rule-target').val();
                    var intermediate = $rule.find('.path-rule-intermediate').val() || '';
                    if (source && target) {
                        rules.push({
                            source: source,
                            target: target,
                            intermediate: intermediate === '' ? 'none' : intermediate,
                            index: i
                        });
                    }
                });

                // 3. If no rules, show all pairs (backward compatibility)
                if (rules.length === 0) {
                    $('.language-pair-row').show();
                    $('.no-pairs-message').remove();
                    return;
                }

                // 4. Expand all rules into all possible pairs
                var pairToRules = {};
                rules.forEach(function (rule) {
                    var sources = (rule.source === 'all') ? allowedSources : [rule.source];
                    var targets = (rule.target === 'all') ? allowedTargets : [rule.target];
                    sources.forEach(function (src) {
                        targets.forEach(function (tgt) {
                            if (src === tgt) return;
                            if (rule.intermediate === 'none' || rule.intermediate === '') {
                                // Direct pair
                                var key = src + '_to_' + tgt;
                                if (!pairToRules[key]) pairToRules[key] = [];
                                pairToRules[key].push({
                                    type: 'direct',
                                    rule: rule
                                });
                            } else {
                                // Via intermediate: src->inter and inter->tgt
                                // Only create pairs if source/target are different from intermediate
                                if (src !== rule.intermediate) {
                                    var key1 = src + '_to_' + rule.intermediate;
                                    if (!pairToRules[key1]) pairToRules[key1] = [];
                                    pairToRules[key1].push({
                                        type: 'via',
                                        rule: rule,
                                        inter: rule.intermediate
                                    });
                                }
                                if (rule.intermediate !== tgt) {
                                    var key2 = rule.intermediate + '_to_' + tgt;
                                    if (!pairToRules[key2]) pairToRules[key2] = [];
                                    pairToRules[key2].push({
                                        type: 'via',
                                        rule: rule,
                                        inter: rule.intermediate
                                    });
                                }
                            }
                        });
                    });
                });

                // 5. Show/hide language pair rows
                var visiblePairs = 0;
                $('.language-pair-row').each(function () {
                    var $row = $(this);
                    var pairKey = $row.data('pair');
                    var matchingRules = pairToRules[pairKey] || [];

                    if (matchingRules.length > 0) {
                        $row.show();
                        visiblePairs++;
                    } else {
                        $row.hide();
                    }
                });

                // Show message if no pairs visible
                var $table = $('.language-pair-row').closest('table');
                var $noPairsMsg = $table.find('.no-pairs-message');
                if (visiblePairs === 0 && $('.language-pair-row').length > 0) {
                    if ($noPairsMsg.length === 0) {
                        $table.find('tbody').prepend(
                            '<tr class="no-pairs-message"><td colspan="2" style="text-align: center; padding: 20px; color: #666;"><em>' +
                            'No language pairs match the current path rules. Adjust your rules or add a rule that covers the pairs you need.' +
                            '</em></td></tr>'
                        );
                    }
                } else {
                    $noPairsMsg.remove();
                }
            }
        };

        // Assistant loading for Language Paths tab
        window.PolyTransAssistants = {
            assistants: [],
            assistantsLoaded: false,

            loadAssistants: function () {
                // Only load if we're on Language Paths tab and assistants not already loaded
                if (!$('#language-paths-settings').is(':visible')) {
                    return;
                }

                if (this.assistantsLoaded) {
                    this.populateAssistantSelects();
                    return;
                }

                var $loading = $('#assistants-loading');
                var $error = $('#assistants-error');

                $loading.show();
                $error.hide();

                var apiKey = $('#openai-api-key').val() || '';

                // Get ajax_url from multiple possible sources
                var ajaxUrl = null;
                if (typeof polytrans_openai !== 'undefined' && polytrans_openai.ajax_url) {
                    ajaxUrl = polytrans_openai.ajax_url;
                } else if (typeof PolyTransAjax !== 'undefined' && PolyTransAjax.ajaxurl) {
                    ajaxUrl = PolyTransAjax.ajaxurl;
                } else if (typeof ajaxurl !== 'undefined') {
                    ajaxUrl = ajaxurl; // WordPress admin global
                }

                // Get nonce - OpenAI uses 'polytrans_openai_nonce'
                var nonce = null;
                if (typeof polytrans_openai !== 'undefined' && polytrans_openai.nonce) {
                    nonce = polytrans_openai.nonce;
                } else if (typeof PolyTransAjax !== 'undefined' && PolyTransAjax.openai_nonce) {
                    nonce = PolyTransAjax.openai_nonce;
                } else {
                    // Fallback: try form nonce (may not work for OpenAI endpoint)
                    var $nonceInput = $('input[name="_wpnonce"]');
                    if ($nonceInput.length) {
                        nonce = $nonceInput.val();
                    }
                }

                if (!ajaxUrl) {
                    console.error('ajaxurl is not available');
                    $error.show().find('p').text('AJAX URL not available');
                    $loading.hide();
                    return;
                }

                var self = this;
                $.ajax({
                    url: ajaxUrl,
                    type: 'POST',
                    data: {
                        action: 'polytrans_load_assistants',
                        api_key: apiKey,
                        nonce: nonce
                    },
                    success: function (response) {
                        if (response.success) {
                            self.assistants = response.data;
                            self.assistantsLoaded = true;
                            self.populateAssistantSelects();
                        } else {
                            console.error('Assistant loading failed:', response.data);
                            $error.show().find('p').text(response.data || 'Unknown error');
                            self.handleAssistantLoadingError(response.data || 'Failed to load assistants');
                        }
                    },
                    error: function (xhr, status, error) {
                        console.error('AJAX error loading assistants:', {
                            xhr: xhr,
                            status: status,
                            error: error,
                            responseText: xhr.responseText
                        });
                        $error.show().find('p').text('Network error: ' + error);
                        self.handleAssistantLoadingError('Network error: ' + error);
                    },
                    complete: function () {
                        $loading.hide();
                    }
                });
            },

            // Name of an assistant/provider id, for labels.
            assistantName: function (id) {
                var groups = this.assistants || {};
                var found = '';
                Object.keys(groups).forEach(function (group) {
                    (groups[group] || []).forEach(function (assistant) {
                        if (!found && assistant.id === id) {
                            found = assistant.name;
                        }
                    });
                });
                return found || id;
            },

            // One provider/assistant dropdown: an empty option, then every group.
            fillSelect: function ($select, currentValue, emptyLabel) {
                var groupedAssistants = this.assistants || {};

                // Clear existing options
                $select.empty();
                $select.append($('<option></option>')
                    .attr('value', '')
                    .text(emptyLabel));

                // Add Translation Providers group
                if (groupedAssistants.providers && groupedAssistants.providers.length > 0) {
                    var $providersGroup = $('<optgroup label="Translation Providers"></optgroup>');
                    groupedAssistants.providers.forEach(function (provider) {
                        var option = $('<option></option>')
                            .attr('value', provider.id)
                            .text(provider.name + (provider.description ? ' - ' + provider.description : ''));
                        $providersGroup.append(option);
                    });
                    $select.append($providersGroup);
                }

                // Add Managed Assistants group
                if (groupedAssistants.managed && groupedAssistants.managed.length > 0) {
                    var $managedGroup = $('<optgroup label="Managed Assistants"></optgroup>');
                    groupedAssistants.managed.forEach(function (assistant) {
                        var option = $('<option></option>')
                            .attr('value', assistant.id)
                            .text(assistant.name + ' (' + assistant.model + ')');
                        $managedGroup.append(option);
                    });
                    $select.append($managedGroup);
                }

                // Add OpenAI API Assistants group
                if (groupedAssistants.openai && groupedAssistants.openai.length > 0) {
                    var $openaiGroup = $('<optgroup label="OpenAI API Assistants"></optgroup>');
                    groupedAssistants.openai.forEach(function (assistant) {
                        var option = $('<option></option>')
                            .attr('value', assistant.id)
                            .text(assistant.name + ' (' + assistant.model + ')');
                        $openaiGroup.append(option);
                    });
                    $select.append($openaiGroup);
                }

                // Add Claude Projects group (future)
                if (groupedAssistants.claude && groupedAssistants.claude.length > 0) {
                    var $claudeGroup = $('<optgroup label="Claude Projects"></optgroup>');
                    groupedAssistants.claude.forEach(function (assistant) {
                        var option = $('<option></option>')
                            .attr('value', assistant.id)
                            .text(assistant.name + ' (' + assistant.model + ')');
                        $claudeGroup.append(option);
                    });
                    $select.append($claudeGroup);
                }

                // Add Gemini Tuned Models group (future)
                if (groupedAssistants.gemini && groupedAssistants.gemini.length > 0) {
                    var $geminiGroup = $('<optgroup label="Gemini Tuned Models"></optgroup>');
                    groupedAssistants.gemini.forEach(function (assistant) {
                        var option = $('<option></option>')
                            .attr('value', assistant.id)
                            .text(assistant.name + ' (' + assistant.model + ')');
                        $geminiGroup.append(option);
                    });
                    $select.append($geminiGroup);
                }

                // Managed assistants that exist but cannot be used now (provider
                // disabled, no API key): listed disabled with the reason, so an
                // empty dropdown is never left unexplained.
                if (groupedAssistants.unavailable && groupedAssistants.unavailable.length > 0) {
                    var $unavailableGroup = $('<optgroup label="Unavailable assistants"></optgroup>');
                    groupedAssistants.unavailable.forEach(function (assistant) {
                        var option = $('<option></option>')
                            .attr('value', assistant.id)
                            .prop('disabled', true)
                            .text(assistant.name + ' (' + assistant.model + ') — ' + assistant.unavailable_reason);
                        $unavailableGroup.append(option);
                    });
                    $select.append($unavailableGroup);
                }

                // Set the selected value. A saved value whose option is disabled
                // or missing is still shown as selected: the hidden input keeps
                // it, and the dropdown must not pretend nothing is mapped.
                if (currentValue) {
                    var $current = $select.find('option').filter(function () {
                        return this.value === currentValue;
                    });
                    if ($current.length === 0) {
                        $current = $('<option></option>')
                            .attr('value', currentValue)
                            .prop('disabled', true)
                            .text(currentValue + ' — not found');
                        $select.append($current);
                    }
                    $current.prop('selected', true);
                }

            },

            // Translator of a path rule's dropdown, filled from the same list.
            populateRuleSelects: function ($scope) {
                var self = this;
                ($scope || $(document)).find('.path-rule-assistant').each(function () {
                    var $select = $(this);
                    var currentValue = $select.val() || $select.data('selected') || '';
                    self.fillSelect($select, currentValue, 'From mapping only');
                    // A disabled option is not submitted: keep a saved translator
                    // that is missing or unavailable instead of dropping it on save.
                    $select.find('option:selected').prop('disabled', false);
                });
            },

            populateAssistantSelects: function () {
                var groupedAssistants = this.assistants || {};

                // Use a slight delay to ensure DOM is ready
                var self = this;
                setTimeout(function () {
                    var $selects = $('.openai-assistant-select');

                    $selects.each(function () {
                        var $select = $(this);
                        var pairKey = $select.data('pair');
                        var currentValue = $select.data('selected') || '';
                        var $hiddenInput = $('.openai-assistant-hidden[data-pair="' + pairKey + '"]');

                        self.fillSelect($select, currentValue, 'No provider/assistant selected');

                        // Handle selection changes - update the hidden input
                        $select.off('change.assistants').on('change.assistants', function () {
                            var newValue = $(this).val();
                            if ($hiddenInput.length) {
                                $hiddenInput.val(newValue);
                            }
                        });
                    });
                    self.populateRuleSelects();
                    self.refreshMappingDefaults();
                }, 100);
            },

            // Empty mapping entries say which rule translator will be used instead.
            refreshMappingDefaults: function () {
                var self = this;
                if (!this.assistantsLoaded) {
                    return;
                }
                var rules = [];
                $('#path-rules-table .path-rule-row').each(function () {
                    var $rule = $(this);
                    rules.push({
                        source: $rule.find('.path-rule-source').val(),
                        target: $rule.find('.path-rule-target').val(),
                        intermediate: $rule.find('.path-rule-intermediate').val() || '',
                        assistant: $rule.find('.path-rule-assistant').val() || ''
                    });
                });
                var matches = function (ruleLang, lang) {
                    return ruleLang === 'all' || ruleLang === lang;
                };
                $('.language-pair-row').each(function () {
                    var src = $(this).data('source');
                    var tgt = $(this).data('target');
                    var best = null;
                    var bestScore = 0;
                    rules.forEach(function (rule) {
                        if (!rule.assistant) {
                            return;
                        }
                        var inter = rule.intermediate;
                        var covers = inter === ''
                            ? (matches(rule.source, src) && matches(rule.target, tgt))
                            : ((inter === tgt && matches(rule.source, src)) || (inter === src && matches(rule.target, tgt)));
                        if (!covers) {
                            return;
                        }
                        var score = (rule.source === 'all' ? 0 : 1) + (rule.target === 'all' ? 0 : 1) + 1;
                        if (score >= bestScore) {
                            best = rule;
                            bestScore = score;
                        }
                    });
                    var label = best
                        ? 'Default from path rule: ' + self.assistantName(best.assistant)
                        : 'No provider/assistant selected';
                    $(this).find('.openai-assistant-select option[value=""]').text(label);
                });
            },

            handleAssistantLoadingError: function (errorMessage) {
                $('.openai-assistant-select').each(function () {
                    var $select = $(this);
                    var pairKey = $select.data('pair');
                    var currentValue = $select.data('selected') || '';
                    var $hiddenInput = $('.openai-assistant-hidden[data-pair="' + pairKey + '"]');

                    // Clear and show error option
                    $select.empty();
                    $select.append($('<option></option>')
                        .attr('value', '')
                        .text('⚠ Failed to load assistants'));

                    // If there was a current value, add it as an option so it's preserved
                    if (currentValue) {
                        $select.append($('<option></option>')
                            .attr('value', currentValue)
                            .text('Current: ' + currentValue)
                            .prop('selected', true));
                    }
                });
            }
        };

        // Initialize tabs
        initTabs();

        // Load assistants if Language Paths tab is already visible on page load
        if ($('#language-paths-settings').is(':visible')) {
            window.PolyTransAssistants.loadAssistants();
        }

        // Secret generator button logic (handles multiple buttons via data-target)
        function randomSecret(length) {
            var array = new Uint8Array(length);
            if (window.crypto && window.crypto.getRandomValues) {
                window.crypto.getRandomValues(array);
            } else {
                for (var i = 0; i < length; i++) array[i] = Math.floor(Math.random() * 256);
            }
            return btoa(String.fromCharCode.apply(null, array)).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '').substring(0, length);
        }

        $('.generate-secret-btn').each(function() {
            var btn = this;
            var targetId = $(btn).data('target');
            var input = document.getElementById(targetId);
            if (!input) return;

            var initialSecret = input.getAttribute('data-initial') || '';
            var confirmOverwrite = initialSecret.trim() !== '';

            $(btn).on('click', function(e) {
                e.preventDefault();
                // Only ask once, and only if there was a value set before entering the form
                if (confirmOverwrite && input.value && input.value.trim() !== '') {
                    if (!window.confirm('A secret was already set before opening this page. Do you want to overwrite it with a new one?')) {
                        return;
                    }
                    confirmOverwrite = false; // Only ask once
                }
                input.value = randomSecret(32);
                input.focus();
            });
        });

        // Toggle secret visibility (show/hide)
        $('.toggle-secret-btn').each(function() {
            var btn = $(this);
            var targetId = btn.data('target');
            var input = document.getElementById(targetId);
            if (!input) return;

            btn.on('click', function(e) {
                e.preventDefault();
                if (input.type === 'password') {
                    input.type = 'text';
                    btn.text(polytransSettings.i18n?.hide || 'Hide');
                } else {
                    input.type = 'password';
                    btn.text(polytransSettings.i18n?.show || 'Show');
                }
            });
        });

        // Handle secret method changes to show/hide custom header field (receiver)
        $('select[name="translation_receiver_secret_method"]').on('change', function() {
            var selectedMethod = $(this).val();
            var customHeaderSection = $('#receiver-custom-header-section');

            if (selectedMethod === 'header_custom') {
                customHeaderSection.show();
            } else {
                customHeaderSection.hide();
            }
        });

        // Handle secret method changes to show/hide custom header field (endpoint)
        $('select[name="translation_endpoint_secret_method"]').on('change', function() {
            var selectedMethod = $(this).val();
            var customHeaderSection = $('#endpoint-custom-header-section');

            if (selectedMethod === 'header_custom') {
                customHeaderSection.show();
            } else {
                customHeaderSection.hide();
            }
        });

        // Handle transport mode changes to show/hide external settings
        $('select[name="translation_transport_mode"]').on('change', function() {
            var selectedMode = $(this).val();
            var externalSettings = $('#external-mode-settings');
            var internalWarning = $('#internal-mode-warning');

            if (selectedMode === 'external') {
                externalSettings.show();
                internalWarning.hide();
            } else {
                externalSettings.hide();
                internalWarning.show();
            }
        });

        // Handle server role changes to show/hide translation-only warning and virtual workflows
        $('select[name="translation_server_role"]').on('change', function() {
            var selectedRole = $(this).val();
            var translationOnlyWarning = $('#translation-only-warning');
            var virtualWorkflowsSection = $('#virtual-workflows-section');

            if (selectedRole === 'translation_only') {
                translationOnlyWarning.show();
                virtualWorkflowsSection.show();
            } else {
                translationOnlyWarning.hide();
                virtualWorkflowsSection.hide();
            }
        });

        // Handle dispatch mode changes to show/hide cleanup option
        $('select[name="outgoing_translation_dispatch_mode"]').on('change', function() {
            var selectedMode = $(this).val();
            var cleanupSection = $('#after-workflows-cleanup-section');

            if (selectedMode === 'after_workflows') {
                cleanupSection.show();
            } else {
                cleanupSection.hide();
            }
            updateNoWorkflowsWarning();
        });

        // Handle workflow mode and database changes for warning
        $('select[name="received_translation_workflow_mode"], select[name="external_same_database"]').on('change', function() {
            updateNoWorkflowsWarning();
        });

        // Function to show/hide "no workflows" warning
        function updateNoWorkflowsWarning() {
            var dispatchMode = $('select[name="outgoing_translation_dispatch_mode"]').val();
            var workflowMode = $('select[name="received_translation_workflow_mode"]').val();
            var sameDatabase = $('select[name="external_same_database"]').val();
            var warningDiv = $('#no-workflows-warning');

            // Show warning when: immediate + skip_workflows + same_database
            if (dispatchMode === 'immediate' && workflowMode === 'skip_workflows' && sameDatabase === 'yes') {
                warningDiv.show();
            } else {
                warningDiv.hide();
            }
        }

        // Initial check on page load
        updateNoWorkflowsWarning();

        // Path Rules Management
        // Function to update visual representation of path rule
        function updatePathRuleVisual($row) {
            var source = $row.find('.path-rule-source').val();
            var target = $row.find('.path-rule-target').val();
            var intermediate = $row.find('.path-rule-intermediate').val() || '';
            
            var sourceText = source === 'all' ? PolyTransAjax.i18n.all || 'All' : $row.find('.path-rule-source option:selected').text();
            var targetText = target === 'all' ? PolyTransAjax.i18n.all || 'All' : $row.find('.path-rule-target option:selected').text();
            var intermediateText = intermediate === '' ? (PolyTransAjax.i18n.none_direct || 'None (Direct)') : $row.find('.path-rule-intermediate option:selected').text();
            
            var esc = PolyTransEscape.html;
            var $visual = $row.find('.path-rule-visual');
            if (intermediate === '') {
                $visual.html('<span class="path-rule-direct">' + esc(sourceText) + ' → ' + esc(targetText) + '</span>');
            } else {
                $visual.html(
                    '<span>' + esc(sourceText) + '</span>' +
                    '<span class="path-rule-arrow">→</span>' +
                    '<span class="path-rule-intermediate">' + esc(intermediateText) + '</span>' +
                    '<span class="path-rule-arrow">→</span>' +
                    '<span>' + esc(targetText) + '</span>'
                );
            }
        }
        
        // Update visual for existing rules on change
        $(document).on('change', '.path-rule-source, .path-rule-target, .path-rule-intermediate', function() {
            var $row = $(this).closest('.path-rule-row');
            updatePathRuleVisual($row);
        });
        
        // Initialize visuals for existing rules
        $('.path-rule-row').each(function() {
            updatePathRuleVisual($(this));
        });
        
        // Add path rule
        $('#add-path-rule').on('click', function() {
            // Unique key: counting rows reused an index after a removal and overwrote that rule.
            var ruleIndex = 'n' + Date.now();
            var langs = window.polytransLanguages || {};
            var esc = PolyTransEscape.html;
            var langOptions = '';
            for (var langCode in langs) {
                langOptions += '<option value="' + esc(langCode) + '">' + esc(langs[langCode]) + '</option>';
            }
            
            var newRow = $('<tr class="path-rule-row">' +
                '<td>' +
                    '<select name="openai_path_rules[' + ruleIndex + '][source]" class="path-rule-source path-rule-select" required>' +
                        '<option value="all">' + esc(PolyTransAjax.i18n.all || 'All') + '</option>' +
                        langOptions +
                    '</select>' +
                '</td>' +
                '<td>' +
                    '<select name="openai_path_rules[' + ruleIndex + '][target]" class="path-rule-target path-rule-select" required>' +
                        '<option value="all">' + esc(PolyTransAjax.i18n.all || 'All') + '</option>' +
                        langOptions +
                    '</select>' +
                '</td>' +
                '<td>' +
                    '<select name="openai_path_rules[' + ruleIndex + '][intermediate]" class="path-rule-intermediate path-rule-select">' +
                        '<option value="">' + esc(PolyTransAjax.i18n.none_direct || 'None (Direct)') + '</option>' +
                        langOptions +
                    '</select>' +
                '</td>' +
                '<td>' +
                    '<select name="openai_path_rules[' + ruleIndex + '][assistant]" class="path-rule-assistant path-rule-select">' +
                        '<option value="">From mapping only</option>' +
                    '</select>' +
                '</td>' +
                '<td>' +
                    '<div class="path-rule-visual"></div>' +
                '</td>' +
                '<td>' +
                    '<button type="button" class="button-link remove-rule"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>' +
                '</td>' +
            '</tr>');
            
            var $container = $('#path-rules-container tbody, #path-rules-table tbody');
            if ($container.length === 0) {
                // Create tbody if it doesn't exist
                $('#path-rules-container, #path-rules-table').append('<tbody></tbody>');
                $container = $('#path-rules-container tbody, #path-rules-table tbody');
            }
            $container.append(newRow);
            
            // Initialize visual for new row
            updatePathRuleVisual(newRow);
            var removeLabel = PolyTransAjax.i18n.remove || 'Remove';
            newRow.find('.remove-rule').attr({ title: removeLabel, 'aria-label': removeLabel });
            if (window.PolyTransAssistants && window.PolyTransAssistants.assistantsLoaded) {
                window.PolyTransAssistants.populateRuleSelects(newRow);
            }
            
            // Trigger filtering after adding new rule
            if (window.PolyTransLanguagePaths && window.PolyTransLanguagePaths.updateLanguagePairVisibility) {
                window.PolyTransLanguagePaths.updateLanguagePairVisibility();
            }
        });

        // Remove path rule
        $(document).on('click', '.remove-rule', function() {
            $(this).closest('tr').remove();
            if (window.PolyTransAssistants) {
                window.PolyTransAssistants.refreshMappingDefaults();
            }
            // Trigger filtering after removing rule
            if (window.PolyTransLanguagePaths && window.PolyTransLanguagePaths.updateLanguagePairVisibility) {
                window.PolyTransLanguagePaths.updateLanguagePairVisibility();
            }
        });

        // Trigger filtering when path rule values change
        $(document).on('change', '.path-rule-source, .path-rule-target, .path-rule-intermediate, .path-rule-assistant', function() {
            if (window.PolyTransAssistants) {
                window.PolyTransAssistants.refreshMappingDefaults();
            }
            if (window.PolyTransLanguagePaths && window.PolyTransLanguagePaths.updateLanguagePairVisibility) {
                window.PolyTransLanguagePaths.updateLanguagePairVisibility();
            }
        });

        // Initial filtering on page load
        if (window.PolyTransLanguagePaths && window.PolyTransLanguagePaths.updateLanguagePairVisibility) {
            window.PolyTransLanguagePaths.updateLanguagePairVisibility();
        }

        function formatMaintenanceBytes(bytes) {
            var value = parseInt(bytes || 0, 10);
            if (!Number.isFinite(value) || value <= 0) {
                return '0 B';
            }
            var units = ['B', 'KB', 'MB', 'GB'];
            var unitIndex = 0;
            while (value >= 1024 && unitIndex < units.length - 1) {
                value = value / 1024;
                unitIndex++;
            }
            return value.toFixed(unitIndex === 0 ? 0 : 2) + ' ' + units[unitIndex];
        }

        function formatMaintenanceTime(timestamp) {
            var value = parseInt(timestamp || 0, 10);
            if (!value) {
                return '-';
            }
            return new Date(value * 1000).toLocaleString();
        }

        function showMaintenanceStatus(message, isError) {
            var $status = $('#polytrans-maintenance-status');
            if (!$status.length) {
                return;
            }
            $status
                .removeClass('notice-success notice-error notice-info')
                .addClass(isError ? 'notice-error' : 'notice-success')
                .text(message)
                .show();
        }

        function renderRefinementStorageStats(stats) {
            stats = stats || {};
            $('#refinement-run-storage-total').text(String(stats.total_runs || 0));
            $('#refinement-run-storage-expired').text(String(stats.expired_runs || 0));
            $('#refinement-run-storage-size').text(formatMaintenanceBytes(stats.total_payload_size || 0));
            $('#refinement-run-storage-last-cleanup').text(formatMaintenanceTime(stats.last_cleanup_at || 0));
        }

        function renderLogStorageStats(stats) {
            stats = stats || {};
            $('#polytrans-log-storage-total').text(String(stats.total_logs || 0));
            $('#polytrans-log-storage-old').text(String(stats.old_logs || 0));
            $('#polytrans-log-storage-size').text(formatMaintenanceBytes(stats.total_payload_size || 0));
            $('#polytrans-log-storage-last-cleanup').text(formatMaintenanceTime(stats.last_cleanup_at || 0));
        }

        function currentLogsRetentionDays() {
            var value = parseInt($('#logs-retention-days').val() || '30', 10);
            if (!Number.isFinite(value)) {
                return 30;
            }
            return Math.max(1, Math.min(value, 365));
        }

        function loadMaintenanceStats() {
            if (!$('#refresh-polytrans-maintenance-stats').length) {
                return;
            }
            $.ajax({
                url: PolyTransAjax.ajaxurl,
                type: 'POST',
                data: {
                    action: 'polytrans_maintenance_stats',
                    nonce: PolyTransAjax.nonce,
                    logs_retention_days: currentLogsRetentionDays()
                }
            }).done(function(response) {
                if (!response || !response.success) {
                    showMaintenanceStatus(response && response.data && response.data.message ? response.data.message : 'Failed to load maintenance stats.', true);
                    return;
                }
                renderLogStorageStats(response.data.logs || {});
                renderRefinementStorageStats(response.data.refinement_runs || {});
            }).fail(function() {
                showMaintenanceStatus('Failed to load maintenance stats.', true);
            });
        }

        function cleanupLogs(mode) {
            var truncate = mode === 'all';
            if (truncate && !confirm('Truncate all translation logs in the database? This cannot be undone.')) {
                return;
            }

            $.ajax({
                url: PolyTransAjax.ajaxurl,
                type: 'POST',
                data: {
                    action: 'polytrans_cleanup_logs',
                    nonce: PolyTransAjax.nonce,
                    mode: truncate ? 'all' : 'old',
                    logs_retention_days: currentLogsRetentionDays()
                }
            }).done(function(response) {
                if (!response || !response.success) {
                    showMaintenanceStatus(response && response.data && response.data.message ? response.data.message : 'Failed to clean logs.', true);
                    return;
                }
                renderLogStorageStats(response.data.stats || {});
                showMaintenanceStatus('Deleted ' + String(response.data.deleted || 0) + ' log entr' + (parseInt(response.data.deleted || 0, 10) === 1 ? 'y.' : 'ies.'), false);
            }).fail(function() {
                showMaintenanceStatus('Failed to clean logs.', true);
            });
        }

        function cleanupRefinementRuns(mode) {
            var deleteAll = mode === 'all';
            if (deleteAll && !confirm('Delete all temporary prompt refinement run payloads? Active refinement sessions may need to be restarted.')) {
                return;
            }

            $.ajax({
                url: PolyTransAjax.ajaxurl,
                type: 'POST',
                data: {
                    action: 'polytrans_cleanup_refinement_runs',
                    nonce: PolyTransAjax.nonce,
                    mode: deleteAll ? 'all' : 'expired'
                }
            }).done(function(response) {
                if (!response || !response.success) {
                    showMaintenanceStatus(response && response.data && response.data.message ? response.data.message : 'Failed to clean refinement runs.', true);
                    return;
                }
                renderRefinementStorageStats(response.data.stats || {});
                showMaintenanceStatus('Deleted ' + String(response.data.deleted || 0) + ' refinement run(s).', false);
            }).fail(function() {
                showMaintenanceStatus('Failed to clean refinement runs.', true);
            });
        }

        $('#refresh-polytrans-maintenance-stats').on('click', function() {
            loadMaintenanceStats();
        });
        $('#logs-retention-days').on('change', function() {
            loadMaintenanceStats();
        });
        $('#cleanup-old-polytrans-logs').on('click', function() {
            cleanupLogs('old');
        });
        $('#truncate-polytrans-logs').on('click', function() {
            cleanupLogs('all');
        });
        $('#cleanup-expired-refinement-runs').on('click', function() {
            cleanupRefinementRuns('expired');
        });
        $('#cleanup-all-refinement-runs').on('click', function() {
            cleanupRefinementRuns('all');
        });

        loadMaintenanceStats();
    });
})(jQuery);
