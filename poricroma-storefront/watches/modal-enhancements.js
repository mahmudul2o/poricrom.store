(function () {
    const byId = (id) => document.getElementById(id);
    const image = byId('modal_watch_img');
    const badge = byId('modal_watch_badge');
    const thumbList = byId('modal_photo_thumbs');
    const previousButton = byId('modal_prev_photo');
    const nextButton = byId('modal_next_photo');
    const zoomPreviousButton = byId('modal_zoom_prev');
    const zoomNextButton = byId('modal_zoom_next');
    const zoomButton = byId('modal_zoom_btn');
    const zoomOverlay = byId('modal_zoom_overlay');
    const zoomImage = byId('modal_zoom_img');
    const colorOptions = byId('modal_color_options');
    const trustPills = byId('modal_trust_pills');
    const swatches = byId('modal_color_swatches');
    const features = byId('modal_feature_icons');
    const price = byId('modal_watch_price');
    const stock = byId('modal_stock_status');
    const ref = byId('modal_watch_ref');
    const about = byId('modal_product_about');
    const addButton = byId('modal_add_btn');
    const orderButton = byId('modal_order_btn');
    const restockPanel = byId('modal_restock_panel');
    const restockPhone = byId('restock_phone');
    const restockButton = byId('restock_subscribe_btn');
    const restockUnsubscribeButton = byId('restock_unsubscribe_btn');
    const restockStatus = byId('restock_panel_status');
    const restockConfigCache = {};
    let restockRequestId = 0;
    let activeWatch = null;
    let activeVariant = null;
    let gallery = [];
    let activeIndex = 0;
    let zoomScale = 1;
    let zoomX = 0;
    let zoomY = 0;
    const zoomPointers = new Map();
    let pinchStartDistance = 0;
    let pinchStartScale = 1;
    let dragStart = null;
    document.body.appendChild(zoomOverlay);

    function escapeHtml(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (character) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[character];
        });
    }

    function resolveImage(path) {
        const value = String(path || '');
        if (!value || /^(https?:)?\/\//i.test(value) || value.charAt(0) === '/') return value;
        return '/watches/' + value.replace(/^\.\//, '');
    }

    function imageEntries(watch, variant) {
        const source = (variant && (variant.images || variant.gallery)) || watch.images || watch.gallery || (variant && (variant.image || variant.imageUrl) ? [variant.image || variant.imageUrl] : []);
        const entries = Array.isArray(source) ? source : [];
        const normalized = entries.map(function (entry) {
            if (typeof entry === 'string') return { src: resolveImage(entry), alt: watch.name || 'Watch' };
            if (!entry || typeof entry !== 'object') return null;
            return {
                src: resolveImage(entry.src || entry.url || entry.image),
                alt: entry.alt || watch.name || 'Watch'
            };
        }).filter(function (entry) { return entry && entry.src; });

        if (!normalized.length) {
            const fallback = (variant && (variant.image || variant.imageUrl)) || watch.image;
            if (fallback) normalized.push({ src: resolveImage(fallback), alt: watch.name || 'Watch' });
        }
        return normalized;
    }

    function pushUniqueEntry(list, entry) {
        if (entry && !list.some(function (existing) { return existing.src === entry.src; })) list.push(entry);
    }

    function buildGallery(watch, variant) {
        const variants = variantsFor(watch);
        const entries = [];
        const hasVariantPhotos = Boolean(variant && ((Array.isArray(variant.images) && variant.images.length) || (Array.isArray(variant.gallery) && variant.gallery.length) || variant.image || variant.imageUrl));
        if (!hasVariantPhotos && watch && watch.image) {
            pushUniqueEntry(entries, { src: resolveImage(watch.image), alt: watch.name || 'Watch' });
        }
        imageEntries(watch, variant).forEach(function (entry) { pushUniqueEntry(entries, entry); });
        if (variants.length > 1) {
            variants.forEach(function (candidate) {
                if (sameVariant(candidate, variant)) return;
                imageEntries(watch, candidate).forEach(function (entry) { pushUniqueEntry(entries, entry); });
            });
        }
        if (watch && watch.image) {
            pushUniqueEntry(entries, { src: resolveImage(watch.image), alt: watch.name || 'Watch' });
        }
        imageEntries(watch, null).forEach(function (entry) { pushUniqueEntry(entries, entry); });
        return entries;
    }

    function variantLabel(variant) {
        return String((variant && (variant.label || variant.name || variant.color || variant.finish || variant.variant)) || '');
    }

    function variantDotColor(variant) {
        const raw = String((variant && (variant.hex || variant.colorHex || variant.colorCode || variant.color || variant.finish || variant.label)) || '').trim();
        if (/rose\s*gold/i.test(raw)) return '#b76e79';
        if (/gold/i.test(raw)) return '#c9a44e';
        if (/silver/i.test(raw)) return '#cbd0d6';
        if (/black/i.test(raw)) return '#18181b';
        if (/blue/i.test(raw)) return '#2563eb';
        if (/white/i.test(raw)) return '#f8fafc';
        if (/^#[0-9a-f]{3,8}$/i.test(raw) || /^[a-z]{3,20}$/i.test(raw)) return raw;
        return '#94a3b8';
    }

    function variantSwatchValue(variant) {
        if (variant && variant.swatchImage) return 'url("' + resolveImage(variant.swatchImage) + '") center/cover no-repeat';
        return variantDotColor(variant);
    }

    function photoViewLabel(src) {
        const value = String(src || '').toLowerCase();
        if (/front|cover/.test(value)) return 'Front view';
        if (/angle|angled|side/.test(value)) return 'Angled view';
        if (/detail|close|macro/.test(value)) return 'Detail view';
        return 'Product view';
    }

    function assuranceFlags(watch) {
        const source = (watch && watch.assurances) || (watch && watch.specs && watch.specs.assurances) || {};
        return {
            genuine: source.genuine !== false,
            warranty: warrantyInfoFromWatch(watch).hasWarranty,
            cod: source.cod !== false
        };
    }

    function warrantyToggle(watchValue, fallback) {
        if (watchValue === undefined || watchValue === null || watchValue === '') return fallback;
        if (typeof watchValue === 'boolean') return watchValue;
        if (typeof watchValue === 'number') return watchValue !== 0;
        const text = String(watchValue).trim().toLowerCase();
        if (['true', '1', 'yes', 'y', 'on', 'enabled', 'active'].includes(text)) return true;
        if (['false', '0', 'no', 'n', 'off', 'disabled', 'none'].includes(text)) return false;
        return fallback;
    }

    function warrantyMonthCount(watchValue) {
        if (watchValue === undefined || watchValue === null || typeof watchValue === 'boolean') return 0;
        if (typeof watchValue === 'object') {
            for (const key of ['months', 'periodMonths', 'durationMonths', 'value', 'duration', 'period']) {
                const parsed = warrantyMonthCount(watchValue[key]);
                if (parsed) return parsed;
            }
            return 0;
        }
        const match = String(watchValue).match(/\d+(?:\.\d+)?/);
        if (!match) return 0;
        let months = parseInt(match[0], 10);
        if (!Number.isFinite(months) || months <= 0) return 0;
        const text = String(watchValue).toLowerCase();
        if (text.includes('year') && !text.includes('month')) months *= 12;
        else if (text.includes('week')) months = Math.max(1, Math.round(months / 4));
        else if (text.includes('day')) months = Math.max(1, Math.round(months / 30));
        return Math.min(120, months);
    }

    function warrantyInfoFromWatch(watch) {
        const source = watch || {};
        const specs = source.specs && typeof source.specs === 'object' ? source.specs : {};
        const info = source.warrantyInfo && typeof source.warrantyInfo === 'object' ? source.warrantyInfo : {};
        const raw = source.warranty && typeof source.warranty === 'object'
            ? source.warranty
            : (specs.warranty && typeof specs.warranty === 'object' ? specs.warranty : {});
        const machine = raw.machine && typeof raw.machine === 'object'
            ? raw.machine
            : (raw.mechanical && typeof raw.mechanical === 'object' ? raw.mechanical : {});
        const color = raw.color && typeof raw.color === 'object' ? raw.color : {};
        const assurances = source.assurances && typeof source.assurances === 'object'
            ? source.assurances
            : (specs.assurances && typeof specs.assurances === 'object' ? specs.assurances : {});
        const general = assurances.warranty;
        const machineMonthsSource = info.machineWarrantyMonths !== undefined ? info.machineWarrantyMonths
            : (machine.months !== undefined ? machine.months : raw.machineWarrantyMonths);
        const colorMonthsSource = info.colorWarrantyMonths !== undefined ? info.colorWarrantyMonths
            : (color.months !== undefined ? color.months : raw.colorWarrantyMonths);
        let machineMonths = warrantyMonthCount(machineMonthsSource);
        let colorMonths = warrantyMonthCount(colorMonthsSource);
        const machineSource = info.machineWarranty !== undefined ? info.machineWarranty
            : (machine.enabled !== undefined ? machine.enabled
                : (raw.machineWarrantyEnabled !== undefined ? raw.machineWarrantyEnabled
                    : (general !== undefined ? general : machineMonths > 0)));
        const colorSource = info.colorWarranty !== undefined ? info.colorWarranty
            : (color.enabled !== undefined ? color.enabled
                : (raw.colorWarrantyEnabled !== undefined ? raw.colorWarrantyEnabled
                    : (general !== undefined ? general : colorMonths > 0)));
        let machineWarranty = warrantyToggle(machineSource, false);
        let colorWarranty = warrantyToggle(colorSource, false);
        const generalEnabled = general === undefined ? true : warrantyToggle(general, false);
        if (!machineMonths && machineWarranty && generalEnabled) machineMonths = 12;
        if (!colorMonths && colorWarranty && generalEnabled) colorMonths = 12;
        if (!machineWarranty) machineMonths = 0;
        if (!colorWarranty) colorMonths = 0;
        const labels = [];
        if (machineWarranty) labels.push('Machine' + (machineMonths ? ' ' + machineMonths + 'm' : ''));
        if (colorWarranty) labels.push('Color' + (colorMonths ? ' ' + colorMonths + 'm' : ''));
        return {
            hasWarranty: machineWarranty || colorWarranty,
            machineWarranty: machineWarranty,
            colorWarranty: colorWarranty,
            machineWarrantyMonths: machineMonths,
            colorWarrantyMonths: colorMonths,
            warrantyMonths: Math.max(machineMonths, colorMonths),
            warrantyLabel: labels.length ? labels.join(' · ') : 'No warranty'
        };
    }

    window.poricromaWarrantyInfo = warrantyInfoFromWatch;

    function plainGlassNote(crystalText) {
        const value = String(crystalText || '').toLowerCase();
        if (!value) return '';
        if (/sapphire/.test(value)) return 'Sapphire crystal: premium scratch resistance.';
        if (/hardlex|hardened|scratch/.test(value)) return 'Hardened glass: strong everyday scratch resistance.';
        if (/resin|mineral/.test(value)) return 'Mineral or resin glass: clear, light and replaceable.';
        return 'Durable glass: wipe with a soft cloth after use.';
    }

    function plainWaterNote(wrText) {
        const value = String(wrText || '');
        if (!value) return '';
        const atm = value.match(/(\d+)\s*atm/i);
        if (atm) {
            const level = Number(atm[1]);
            if (level >= 10) return level + ' ATM · swim and dive friendly';
            if (level >= 5) return level + ' ATM · rain and hand wash safe';
            return level + ' ATM · splash resistant only';
        }
        const meters = value.match(/(\d+)\s*meters?/i);
        if (meters) return meters[1] + 'm · check crown before water exposure';
        return 'Daily splash resistant';
    }

    function variantIdOf(variant) {
        return String((variant && (variant.id || variant.sku || variant.ref || variant.variantId || variantLabel(variant))) || '');
    }

    function sameVariant(first, second) {
        if (!first || !second) return first === second;
        const firstId = variantIdOf(first);
        const secondId = variantIdOf(second);
        if (firstId && secondId) return firstId === secondId;
        return variantLabel(first) === variantLabel(second);
    }

    function cartVariantKey(variant) {
        return variantIdOf(variant) || variantLabel(variant);
    }

    function lineVariantKey(line) {
        return String((line && (line.variantId || line.variantName || line.color || line.finish || line.variant)) || '');
    }

    function lineVariantLabel(line) {
        return String((line && (line.variantName || line.color || line.finish || line.variant)) || 'Standard finish');
    }

    function variantsFor(watch) {
        const source = Array.isArray(watch.variants) && watch.variants.length ? watch.variants : (watch.colors || watch.colorOptions);
        return Array.isArray(source) ? source.map(function (variant, index) {
            if (typeof variant === 'string') return { id: variant, label: variant, color: variant };
            return variant && typeof variant === 'object' ? variant : null;
        }).filter(function (variant) {
            return variant && typeof variant === 'object';
        }) : [];
    }

    function numericPrice(value, fallback) {
        const parsed = Number(String(value == null ? '' : value).replace(/[^\d.-]/g, ''));
        return Number.isFinite(parsed) && parsed > 0 ? parsed : fallback;
    }

    function formatPrice(value) {
        return '৳' + value.toLocaleString('en-US');
    }

    function variantForImage(src) {
        if (!activeWatch || !src) return null;
        const variants = variantsFor(activeWatch);
        for (let i = 0; i < variants.length; i++) {
            const entries = imageEntries(activeWatch, variants[i]);
            if (entries.some(function (entry) { return entry.src === src; })) return variants[i];
        }
        return null;
    }

    function setZoomTransform() {
        zoomImage.style.transform = 'translate(' + zoomX + 'px, ' + zoomY + 'px) scale(' + zoomScale + ')';
        zoomImage.classList.toggle('is-zoomed', zoomScale > 1);
    }

    function resetZoom() {
        zoomScale = 1;
        zoomX = 0;
        zoomY = 0;
        setZoomTransform();
    }

    function zoomDistance() {
        const points = Array.from(zoomPointers.values());
        if (points.length < 2) return 0;
        return Math.hypot(points[0].x - points[1].x, points[0].y - points[1].y);
    }

    function centerActiveThumb() {
        const active = thumbList.querySelector('.modal-photo-thumb.active');
        if (!active || !thumbList.clientWidth) return;
        const target = active.offsetLeft - (thumbList.clientWidth - active.offsetWidth) / 2;
        if (typeof thumbList.scrollTo === 'function') thumbList.scrollTo({ left: target, behavior: 'smooth' });
        else thumbList.scrollLeft = target;
    }

    function renderGallery() {
        const caption = byId('modal_photo_caption');
        if (!gallery.length) {
            thumbList.innerHTML = '';
            thumbList.hidden = true;
            previousButton.hidden = true;
            nextButton.hidden = true;
            zoomButton.disabled = true;
            if (caption) caption.hidden = true;
            return;
        }

        const current = gallery[activeIndex];
        image.classList.remove('is-loupe-zoom');
        image.style.transform = 'translate(0px, 0px) scale(1)';
        image.style.transformOrigin = '0 0';
        image.style.transition = '';
        image.src = current.src;
        image.alt = current.alt;
        image.dataset.zoom = current.src;
        previousButton.hidden = gallery.length < 2;
        nextButton.hidden = gallery.length < 2;
        zoomPreviousButton.hidden = gallery.length < 2;
        zoomNextButton.hidden = gallery.length < 2;
        zoomButton.disabled = false;
        thumbList.hidden = gallery.length < 2;
        thumbList.innerHTML = gallery.map(function (entry, index) {
            const owner = variantForImage(entry.src);
            const title = 'View photo ' + (index + 1) + ' · ' + photoViewLabel(entry.src);
            return '<button type="button" class="modal-photo-thumb' + (index === activeIndex ? ' active' : '') + '" data-photo-index="' + index + '" data-variant-key="' + escapeHtml(cartVariantKey(owner)) + '" aria-label="' + escapeHtml(title) + '" title="' + escapeHtml(title) + '" aria-pressed="' + (index === activeIndex) + '"><img src="' + escapeHtml(entry.src) + '" alt=""></button>';
        }).join('');
        centerActiveThumb();

        if (caption) {
            caption.innerHTML = '<span>' + escapeHtml(photoViewLabel(current.src)) + '</span>';
            caption.hidden = false;
        }

        const zoomIsOpen = !zoomOverlay.hidden;
        if (zoomIsOpen) {
            zoomImage.src = current.src;
            zoomImage.alt = current.alt;
            resetZoom();
        }
    }

    function moveGallery(direction) {
        if (gallery.length < 2) return;
        activeIndex = (activeIndex + direction + gallery.length) % gallery.length;
        const currentSrc = gallery[activeIndex] && gallery[activeIndex].src;
        const owner = variantForImage(currentSrc);
        if (owner && !sameVariant(owner, activeVariant) && owner.inStock !== false && owner.available !== false) {
            updateSelectedVariant(owner, { preserveSrc: currentSrc });
            return;
        }
        renderGallery();
    }

    function renderVariants() {
        const variants = variantsFor(activeWatch);
        colorOptions.hidden = variants.length < 2;
        swatches.innerHTML = '';
        if (variants.length < 2) {
            return;
        }

        swatches.innerHTML = variants.map(function (variant, index) {
            const label = variantLabel(variant) || ('Option ' + (index + 1));
            const selected = sameVariant(variant, activeVariant);
            const unavailable = variant.inStock === false || variant.available === false;
            const inCart = Boolean(findCartLine(activeWatch && activeWatch.id, cartVariantKey(variant)));
            const swatchStyle = ' style="--swatch-bg:' + escapeHtml(variantSwatchValue(variant)) + '"';
            return '<button type="button" class="modal-color-swatch' + (selected ? ' active' : '') + (unavailable ? ' unavailable' : '') + (inCart ? ' in-cart' : '') + '" data-variant-index="' + index + '" aria-label="' + escapeHtml('Select ' + label + (unavailable ? ', out of stock' : '') + (inCart ? ', already in cart' : '')) + '" aria-pressed="' + selected + '" title="' + escapeHtml(label + (unavailable ? ' · Out of stock' : '') + (inCart ? ' · In cart' : '')) + '"' + swatchStyle + (unavailable ? ' disabled' : '') + '><span>' + escapeHtml(label) + '</span></button>';
        }).join('');
    }

    function renderFeatures() {
        const variant = activeVariant || {};
        const specs = Object.assign({}, activeWatch.specs || {}, variant.specs || {});
        const waterAndGlass = [plainWaterNote(specs.wr), plainGlassNote(specs.crystal)].filter(Boolean).join(' ');
        const rows = [
            { key: 'movement', label: 'Movement', value: specs.movement, icon: '<circle cx="12" cy="12" r="8"/><path d="M12 7v5l3 2"/>' },
            { key: 'wr', label: 'Water & glass', value: waterAndGlass || specs.wr, icon: '<path d="M12 3s6 7 6 11a6 6 0 0 1-12 0c0-4 6-11 6-11Z"/><path d="M9 15a3 3 0 0 0 3 3"/>' },
            { key: 'strap', label: 'Strap', value: specs.strap, icon: '<rect x="7" y="2.5" width="10" height="19" rx="3"/><path d="M9 6h6M9 18h6"/>' }
        ].filter(function (item) { return String(item.value || '').trim() && !/^[-—]$/.test(String(item.value).trim()); });

        features.innerHTML = rows.map(function (item) {
            return '<div class="modal-feature-item"><svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">' + item.icon + '</svg><span><small>' + item.label + '</small><strong>' + escapeHtml(item.value) + '</strong></span></div>';
        }).join('');
        features.hidden = !rows.length;
    }

    function renderAssurances(watch) {
        if (!trustPills) return;
        const flags = assuranceFlags(watch);
        const warranty = warrantyInfoFromWatch(watch);
        const items = [
            ['genuine', '✓ 100% Genuine Certificate'],
            ['warranty', warranty.hasWarranty ? '🛡️ ' + warranty.warrantyLabel + ' Warranty' : ''],
            ['cod', '🚚 Cash on Delivery']
        ].filter(function (item) { return item[0] === 'warranty' ? Boolean(item[1]) : flags[item[0]]; });
        trustPills.innerHTML = items.map(function (item) {
            return '<span class="m-pill">' + escapeHtml(item[1]) + '</span>';
        }).join('');
        trustPills.hidden = !items.length;
    }

    function updateSelectedVariant(variant, options) {
        const opts = options || {};
        if (!opts.force && sameVariant(activeVariant, variant)) return;
        activeVariant = variant || null;
        const basePrice = numericPrice(activeWatch.price, 0);
        const currentPrice = numericPrice(activeVariant && activeVariant.price, basePrice);
        const origBasePrice = numericPrice(activeWatch.original_price || activeWatch.originalPrice, 0);
        const origPrice = numericPrice(activeVariant && (activeVariant.original_price || activeVariant.originalPrice), origBasePrice);

        price.textContent = activeWatch.demoOnly ? 'Preview only' : formatPrice(currentPrice);

        const origPriceElem = byId('modal_orig_price');
        const discountElem = byId('modal_discount_badge');
        if (origPriceElem) {
            if (!activeWatch.demoOnly && origPrice > currentPrice) {
                origPriceElem.textContent = formatPrice(origPrice);
                origPriceElem.style.display = 'inline-block';
                if (discountElem) {
                    const pct = Math.round(((origPrice - currentPrice) / origPrice) * 100);
                    discountElem.textContent = 'SAVE ' + pct + '%';
                    discountElem.style.display = 'inline-block';
                }
            } else {
                origPriceElem.style.display = 'none';
                if (discountElem) discountElem.style.display = 'none';
            }
        }
        if (ref) ref.textContent = (activeVariant && (activeVariant.ref || activeVariant.sku)) || activeWatch.ref || '—';
        const specs = Object.assign({}, activeWatch.specs || {}, activeVariant && activeVariant.specs || {});
        const brand = String(activeWatch.brand || 'Poricroma');
        const rawCaseText = String(specs.case || 'Standard Case');
        const caseText = rawCaseText.replace(/,?\s*\d+(?:\.\d+)?\s*mm\s*(?:thickness|thick|slim)\b/gi, '');
        const caseThicknessVal = specs.thickness || (function(c) {
            const m = String(c || '').match(/(\d+(?:\.\d+)?)\s*mm\s*(?:thick|thickness|slim)/i);
            return m ? (m[1] + 'mm') : 'Slim profile';
        })(rawCaseText);
        [['spec_brand', brand.charAt(0).toUpperCase() + brand.slice(1)], ['spec_case', caseText],
            ['spec_thickness', caseThicknessVal], ['spec_crystal', specs.crystal], ['spec_dial', specs.dial]].forEach(function (entry) {
            const node = byId(entry[0]);
            if (node) node.textContent = entry[1] || '—';
        });
        const shortAbout = (activeVariant && (activeVariant.description || activeVariant.about)) || activeWatch.description || activeWatch.about || (byId('spec_line') ? '' : activeWatch.shortSpec || '');
        if (about) {
            about.textContent = shortAbout;
            about.hidden = !shortAbout;
        }
        const specLine = byId('spec_line');
        if (specLine) specLine.textContent = String(activeWatch.shortSpec || activeWatch.short_spec || '').replace(/^\s*\d+(?:\.\d+)?\s*mm\s*•\s*/i, '');
        renderFeatures();
        let outOfStock = false;
        if (stock) {
            const unavailable = activeVariant && (activeVariant.inStock === false || activeVariant.available === false);
            outOfStock = Boolean(unavailable || activeWatch.inStock === false);
            const quantity = Number(activeWatch.stockQuantity);
            const lowStock = !outOfStock && activeWatch.stockState === 'low_stock';
            const backInStock = !outOfStock && Boolean(activeWatch.backInStock);
            const showStock = Boolean(activeWatch.demoOnly || outOfStock || lowStock || backInStock);
            if (activeWatch.demoOnly) stock.textContent = 'Sample data · not for sale';
            else if (outOfStock) stock.textContent = 'Out of stock';
            else if (lowStock) stock.textContent = Number.isFinite(quantity) ? `Only ${Math.max(0, quantity)} left` : 'Low stock';
            else if (backInStock) stock.textContent = 'Back in stock';
            else stock.textContent = 'Available to order';
            stock.hidden = !showStock;
            stock.classList.toggle('out-of-stock', outOfStock);
            stock.classList.toggle('low-stock', lowStock);
            stock.classList.toggle('back-in-stock', backInStock);
        }
        syncRestockPanel(Boolean(outOfStock));
        if (addButton) addButton.disabled = Boolean(activeWatch.demoOnly || activeWatch.inStock === false || (activeVariant && (activeVariant.inStock === false || activeVariant.available === false)));
        if (orderButton) orderButton.disabled = Boolean(activeWatch.demoOnly || activeWatch.inStock === false || (activeVariant && (activeVariant.inStock === false || activeVariant.available === false)));
        gallery = buildGallery(activeWatch, activeVariant);
        if (opts.preserveSrc) {
            const preserved = gallery.findIndex(function (entry) { return entry.src === opts.preserveSrc; });
            activeIndex = preserved >= 0 ? preserved : 0;
        } else if (opts.preserveIndex) {
            activeIndex = Math.min(activeIndex, Math.max(0, gallery.length - 1));
        } else {
            activeIndex = 0;
        }
        renderVariants();
        renderGallery();
        syncOrderStripState(activeWatch, activeVariant);
        window.dispatchEvent(new CustomEvent('poricroma:variant-change', {
            detail: {
                watchId: activeWatch && activeWatch.id,
                variantId: cartVariantKey(activeVariant),
                variantName: variantLabel(activeVariant)
            }
        }));
    }

    let mobileSheetController = null;
    function getSheetController() {
        if (!mobileSheetController) {
            mobileSheetController = initMobileSheetGestures();
        }
        return mobileSheetController;
    }

    function readCartLines() {
        try {
            const cart = JSON.parse(localStorage.getItem('poricroma_cart') || '[]');
            return Array.isArray(cart) ? cart : [];
        } catch (e) {
            return [];
        }
    }

    function findCartLine(watchId, variantKey) {
        const key = String(variantKey || '');
        const lines = readCartLines();
        return lines.find(function (line) {
            if (!line || String(line.id || line.watchId || '') !== String(watchId || '')) return false;
            return lineVariantKey(line) === key;
        }) || null;
    }

    function findOtherCartLine(watchId, variantKey) {
        const key = String(variantKey || '');
        return readCartLines().find(function (line) {
            if (!line || String(line.id || line.watchId || '') !== String(watchId || '')) return false;
            return lineVariantKey(line) !== key;
        }) || null;
    }

    function getCartItem(watchId, variantKey) {
        return findCartLine(watchId, variantKey);
    }

    function syncOrderStripState(watch, variant) {
        const target = watch || activeWatch;
        const selectedVariant = variant || activeVariant;
        if (!target) return;
        const modal = byId('quick_view_modal');
        const actionsRow = modal ? modal.querySelector('.modal-actions-row') : null;
        const qtyInput = byId('modal_qty_input');
        const note = byId('modal_variant_cart_note');
        if (!actionsRow) return;

        const key = cartVariantKey(selectedVariant);
        const inCart = findCartLine(target.id, key);
        const otherVariant = findOtherCartLine(target.id, key);
        if (note) {
            note.textContent = otherVariant
                ? lineVariantLabel(otherVariant) + ' is already in your cart. This finish can be added separately.'
                : '';
            note.hidden = !otherVariant;
        }
        if (inCart) {
            if (qtyInput) qtyInput.value = inCart.quantity || 1;
            if (addButton) {
                addButton.innerHTML = '<span>✓ In Cart (' + (inCart.quantity || 1) + ')</span>';
                addButton.classList.add('is-in-cart');
            }
            if (orderButton) {
                orderButton.textContent = 'Order Now';
                orderButton.classList.remove('is-confirming');
            }
        } else {
            if (qtyInput) qtyInput.value = 1;
            if (addButton) {
                addButton.innerHTML = '<span>Add to Cart</span>';
                addButton.classList.remove('is-in-cart');
            }
            if (orderButton) {
                orderButton.textContent = 'Order Now';
                orderButton.classList.remove('is-confirming');
            }
        }
    }

    function alertVariantId(variant) {
        return String((variant && (variant.id || variant.sku || variant.ref || variant.variantId)) || '');
    }

    function normalizeRestockPhone(value) {
        let digits = String(value == null ? '' : value).replace(/[\s\-\+\(\)\.]/g, '');
        if (digits.startsWith('880') && digits.length >= 12) digits = '0' + digits.slice(3);
        else if (digits.startsWith('88') && digits.length > 10) digits = digits.slice(2);
        return digits;
    }

    function syncRestockPanel(outOfStock) {
        if (!restockPanel) return;
        const unavailable = Boolean(outOfStock && activeWatch && !activeWatch.demoOnly);
        const variantId = activeVariant ? alertVariantId(activeVariant) : '';
        const scope = (activeWatch && activeWatch.id || '') + '|' + variantId;
        if (!unavailable) {
            restockRequestId += 1;
            restockPanel.hidden = true;
            restockPanel.dataset.scope = '';
            if (restockStatus) { restockStatus.textContent = ''; restockStatus.hidden = true; }
            if (restockUnsubscribeButton) restockUnsubscribeButton.hidden = true;
            return;
        }
        if (restockPanel.dataset.scope === scope && !restockPanel.hidden && restockButton && !restockButton.disabled) return;

        const requestId = ++restockRequestId;
        const changed = restockPanel.dataset.scope !== scope;
        restockPanel.dataset.scope = scope;
        if (changed) {
            if (restockPhone) restockPhone.value = '';
            if (restockStatus) { restockStatus.textContent = ''; restockStatus.hidden = true; }
            if (restockUnsubscribeButton) restockUnsubscribeButton.hidden = true;
        }
        if (Object.prototype.hasOwnProperty.call(restockConfigCache, scope)) {
            restockPanel.hidden = !restockConfigCache[scope];
            if (restockButton) restockButton.disabled = false;
            return;
        }

        restockPanel.hidden = false;
        if (restockButton) restockButton.disabled = true;
        fetch('/api/stock-alerts/config?watch=' + encodeURIComponent(activeWatch.id || ''), { cache: 'no-store' })
            .then(function (res) { return res.json().catch(function () { return {}; }); })
            .then(function (config) {
                if (requestId !== restockRequestId || restockPanel.dataset.scope !== scope) return;
                const enabled = Boolean(config && config.success !== false && config.enabled !== false);
                restockConfigCache[scope] = enabled;
                restockPanel.hidden = !enabled;
            })
            .catch(function () {
                if (requestId !== restockRequestId || restockPanel.dataset.scope !== scope) return;
                restockConfigCache[scope] = false;
                restockPanel.hidden = true;
            })
            .finally(function () {
                if (requestId === restockRequestId && restockPanel.dataset.scope === scope && restockButton) {
                    restockButton.disabled = false;
                }
            });
    }

    async function subscribeRestock() {
        if (!activeWatch || !restockPhone || !restockButton) return;
        const phone = normalizeRestockPhone(restockPhone.value);
        if (!/^01[3-9][0-9]{8}$/.test(phone)) {
            showRestockStatus('Enter a valid 11-digit Bangladeshi mobile number.', true);
            return;
        }
        restockButton.disabled = true;
        restockButton.textContent = 'Subscribing…';
        try {
            const response = await fetch('/api/stock-alerts/subscribe', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    phone: phone,
                    watchId: activeWatch.id,
                    variantId: alertVariantId(activeVariant),
                    consented: true,
                    consent_text: 'I agree to receive WhatsApp back-in-stock alerts for this timepiece.',
                    consent_version: '2026-11-01',
                    method: 'button',
                    source: 'stock_alert'
                })
            });
            const result = await response.json().catch(function () { return {}; });
            if (!response.ok || !result.success) throw new Error((result && result.error) || 'Could not save the alert.');
            if (result.already_available) {
                restockPanel.hidden = true;
                if (restockUnsubscribeButton) restockUnsubscribeButton.hidden = true;
                return;
            }
            showRestockStatus('Done — we will message you when it is back.', false);
            if (restockUnsubscribeButton) restockUnsubscribeButton.hidden = false;
        } catch (error) {
            showRestockStatus((error && error.message) || 'Could not save the alert. Please try again.', true);
        } finally {
            restockButton.disabled = false;
            restockButton.textContent = 'Notify me';
        }
    }

    async function unsubscribeRestock() {
        if (!activeWatch || !restockPhone || !restockUnsubscribeButton) return;
        const phone = normalizeRestockPhone(restockPhone.value);
        if (!/^01[3-9][0-9]{8}$/.test(phone)) {
            showRestockStatus('Enter the phone number used for this alert.', true);
            return;
        }
        restockUnsubscribeButton.disabled = true;
        restockUnsubscribeButton.textContent = 'Removing…';
        try {
            const response = await fetch('/api/stock-alerts/unsubscribe', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    phone: phone,
                    watchId: activeWatch.id,
                    variantId: alertVariantId(activeVariant)
                })
            });
            const result = await response.json().catch(function () { return {}; });
            if (!response.ok || !result.success) throw new Error((result && result.error) || 'Could not remove the alert.');
            restockUnsubscribeButton.hidden = true;
            showRestockStatus('Alert removed.', false);
        } catch (error) {
            showRestockStatus((error && error.message) || 'Could not remove the alert. Please try again.', true);
        } finally {
            restockUnsubscribeButton.disabled = false;
            restockUnsubscribeButton.textContent = 'Remove alert';
        }
    }

    function showRestockStatus(message, isError) {
        if (!restockStatus) return;
        restockStatus.textContent = message;
        restockStatus.hidden = false;
        restockStatus.classList.toggle('is-error', Boolean(isError));
    }

    if (restockButton) restockButton.addEventListener('click', subscribeRestock);
    if (restockUnsubscribeButton) restockUnsubscribeButton.addEventListener('click', unsubscribeRestock);
    if (restockPhone) restockPhone.addEventListener('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            if (restockUnsubscribeButton && !restockUnsubscribeButton.hidden) unsubscribeRestock();
            else subscribeRestock();
        }
    });

    function dockMobileActionsRow() {
        const modal = byId('quick_view_modal');
        if (!modal) return;
        const card = modal.querySelector('.modal-card');
        const detailsCol = modal.querySelector('.modal-details-col');
        const actionsRow = modal.querySelector('.modal-actions-row');
        if (!card || !actionsRow || !detailsCol) return;

        if (window.innerWidth <= 640) {
            if (actionsRow.parentElement !== card) {
                card.appendChild(actionsRow);
            }
        } else {
            if (actionsRow.parentElement !== detailsCol) {
                detailsCol.appendChild(actionsRow);
            }
        }
    }

    function open(watch, preferredVariantId) {
        activeWatch = watch;
        dockMobileActionsRow();
        const variants = variantsFor(watch);
        const preferred = String(preferredVariantId || '');
        activeVariant = variants.find(function (variant) {
            return preferred && (variantIdOf(variant) === preferred || variantLabel(variant) === preferred);
        }) || variants.find(function (variant) { return variant.inStock !== false && variant.available !== false; }) || variants[0] || null;
        renderAssurances(watch);
        renderFeatures();
        updateSelectedVariant(activeVariant, { force: true });
        const controller = getSheetController();
        if (controller) controller.resetToPeek();
        syncOrderStripState(watch, activeVariant);
        return activeVariant;
    }

    function maxQuantity() {
        const available = Number(activeWatch && activeWatch.stockQuantity);
        return Number.isFinite(available) && available > 0 ? Math.min(10, Math.floor(available)) : 10;
    }

    function lineItem(quantity) {
        if (!activeWatch || activeWatch.demoOnly) return null;
        const variantName = variantLabel(activeVariant);
        return {
            id: activeWatch.id,
            brand: activeWatch.brand,
            name: activeWatch.name,
            ref: (activeVariant && activeVariant.ref) || activeWatch.ref,
            price: numericPrice(activeVariant && activeVariant.price, numericPrice(activeWatch.price, 0)),
            image: (gallery[activeIndex] && gallery[activeIndex].src) || resolveImage(activeWatch.image),
            quantity: Math.min(maxQuantity(), Math.max(1, Number(quantity) || 1)),
            variantId: cartVariantKey(activeVariant),
            variantName: variantName || 'Standard finish',
            color: (activeVariant && (activeVariant.color || activeVariant.finish)) || variantName || '',
            assurances: assuranceFlags(activeWatch)
        };
    }

    function openZoom() {
        if (!gallery.length) return;
        zoomImage.src = gallery[activeIndex].src;
        zoomImage.alt = gallery[activeIndex].alt;
        zoomOverlay.hidden = false;
        zoomOverlay.setAttribute('aria-hidden', 'false');
        resetZoom();
    }

    function closeZoom() {
        zoomOverlay.hidden = true;
        zoomOverlay.setAttribute('aria-hidden', 'true');
        zoomPointers.clear();
        resetZoom();
    }

    previousButton.addEventListener('click', function () { moveGallery(-1); });
    nextButton.addEventListener('click', function () { moveGallery(1); });
    zoomButton.addEventListener('click', openZoom);
    byId('modal_zoom_close').addEventListener('click', closeZoom);
    byId('modal_zoom_prev').addEventListener('click', function () { moveGallery(-1); });
    byId('modal_zoom_next').addEventListener('click', function () { moveGallery(1); });
    zoomOverlay.addEventListener('click', function (event) {
        if (event.target === zoomOverlay) closeZoom();
    });
    zoomImage.addEventListener('dblclick', function () {
        zoomScale = zoomScale > 1 ? 1 : 2;
        if (zoomScale === 1) { zoomX = 0; zoomY = 0; }
        setZoomTransform();
    });
    zoomOverlay.addEventListener('wheel', function (event) {
        if (event.target.closest('button')) return;
        event.preventDefault();
        zoomScale = Math.min(4, Math.max(1, zoomScale + (event.deltaY < 0 ? 0.25 : -0.25)));
        if (zoomScale === 1) { zoomX = 0; zoomY = 0; }
        setZoomTransform();
    }, { passive: false });
    zoomOverlay.addEventListener('pointerdown', function (event) {
        if (event.target.closest('button')) return;
        zoomPointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
        if (zoomPointers.size === 2) {
            pinchStartDistance = zoomDistance();
            pinchStartScale = zoomScale;
            dragStart = null;
        } else if (zoomPointers.size === 1 && zoomScale > 1) {
            dragStart = { x: event.clientX, y: event.clientY, zoomX: zoomX, zoomY: zoomY };
        }
        zoomOverlay.setPointerCapture(event.pointerId);
    });
    zoomOverlay.addEventListener('pointermove', function (event) {
        if (!zoomPointers.has(event.pointerId)) return;
        zoomPointers.set(event.pointerId, { x: event.clientX, y: event.clientY });
        if (zoomPointers.size >= 2) {
            const distance = zoomDistance();
            if (pinchStartDistance) zoomScale = Math.min(4, Math.max(1, pinchStartScale * distance / pinchStartDistance));
            if (zoomScale === 1) { zoomX = 0; zoomY = 0; }
            setZoomTransform();
        } else if (dragStart && zoomScale > 1) {
            zoomX = dragStart.zoomX + event.clientX - dragStart.x;
            zoomY = dragStart.zoomY + event.clientY - dragStart.y;
            setZoomTransform();
        }
    });
    function endZoomPointer(event) {
        zoomPointers.delete(event.pointerId);
        if (zoomPointers.size < 2) pinchStartDistance = 0;
        if (zoomPointers.size === 1 && zoomScale > 1) {
            const point = Array.from(zoomPointers.values())[0];
            dragStart = { x: point.x, y: point.y, zoomX: zoomX, zoomY: zoomY };
        } else if (!zoomPointers.size) dragStart = null;
    }
    zoomOverlay.addEventListener('pointerup', endZoomPointer);
    zoomOverlay.addEventListener('pointercancel', endZoomPointer);
    thumbList.addEventListener('click', function (event) {
        const button = event.target.closest('[data-photo-index]');
        if (!button) return;
        const nextIndex = Number(button.dataset.photoIndex) || 0;
        const nextSrc = gallery[nextIndex] && gallery[nextIndex].src;
        const owner = variantForImage(nextSrc);
        if (owner && !sameVariant(owner, activeVariant) && owner.inStock !== false && owner.available !== false) {
            updateSelectedVariant(owner, { preserveSrc: nextSrc });
            return;
        }
        activeIndex = nextIndex;
        renderGallery();
    });
    swatches.addEventListener('click', function (event) {
        const button = event.target.closest('[data-variant-index]');
        if (!button || !activeWatch) return;
        const variant = variantsFor(activeWatch)[Number(button.dataset.variantIndex)];
        if (variant && variant.inStock !== false && variant.available !== false) updateSelectedVariant(variant);
    });
    image.parentElement.addEventListener('touchstart', function (event) {
        if (event.touches.length === 1) {
            image.dataset.touchStartX = String(event.touches[0].clientX);
            image.dataset.touchStartY = String(event.touches[0].clientY);
        }
    }, { passive: true });
    image.parentElement.addEventListener('touchend', function (event) {
        const startX = Number(image.dataset.touchStartX);
        const startY = Number(image.dataset.touchStartY);
        if (!Number.isFinite(startX) || !event.changedTouches.length) return;
        const deltaX = event.changedTouches[0].clientX - startX;
        const deltaY = event.changedTouches[0].clientY - (Number.isFinite(startY) ? startY : event.changedTouches[0].clientY);
        if (Math.abs(deltaX) > 40 && Math.abs(deltaX) > Math.abs(deltaY) * 1.4) {
            moveGallery(deltaX > 0 ? -1 : 1);
        }
        delete image.dataset.touchStartX;
        delete image.dataset.touchStartY;
    }, { passive: true });
    // Deep Interactive Loupe Hover Zoom on Main Watch Image (Panning with Cursor)
    const imgContainer = image ? (image.closest('.modal-img-container') || image.parentElement) : null;
    if (imgContainer && image) {
        let isHovered = false;
        let zoomRaf = null;
        const ZOOM_SCALE = 2.5;

        function updateZoomAt(clientX, clientY) {
            const rect = imgContainer.getBoundingClientRect();
            if (rect.width <= 0 || rect.height <= 0) return;

            // Clamped percentage [0, 1] across container width and height
            const pX = Math.max(0, Math.min(1, (clientX - rect.left) / rect.width));
            const pY = Math.max(0, Math.min(1, (clientY - rect.top) / rect.height));

            // Translation offset:
            // When cursor is at 0%, pan is 0px (left/top edge aligns with container)
            // When cursor is at 100%, pan is -(ZOOM_SCALE - 1) * dimension (right/bottom edge aligns)
            // The point directly under cursor stays precisely beneath cursor!
            const tX = -pX * (ZOOM_SCALE - 1) * rect.width;
            const tY = -pY * (ZOOM_SCALE - 1) * rect.height;

            image.style.transformOrigin = '0 0';
            image.style.transform = 'translate(' + tX.toFixed(2) + 'px, ' + tY.toFixed(2) + 'px) scale(' + ZOOM_SCALE + ')';
        }

        imgContainer.addEventListener('mouseenter', function (e) {
            if (window.matchMedia && window.matchMedia('(hover: none) and (pointer: coarse)').matches) return;
            isHovered = true;
            image.classList.add('is-loupe-zoom');
            image.style.transition = 'transform 0.16s cubic-bezier(0.16, 1, 0.3, 1)';
            updateZoomAt(e.clientX, e.clientY);
            setTimeout(function () {
                if (isHovered) {
                    image.style.transition = 'none';
                }
            }, 160);
        });

        imgContainer.addEventListener('mousemove', function (e) {
            if (!isHovered) return;
            if (zoomRaf) cancelAnimationFrame(zoomRaf);
            const cx = e.clientX;
            const cy = e.clientY;
            zoomRaf = requestAnimationFrame(function () {
                updateZoomAt(cx, cy);
            });
        });

        imgContainer.addEventListener('mouseleave', function () {
            isHovered = false;
            if (zoomRaf) cancelAnimationFrame(zoomRaf);
            image.classList.remove('is-loupe-zoom');
            image.style.transition = 'transform 0.22s cubic-bezier(0.16, 1, 0.3, 1)';
            image.style.transform = 'translate(0px, 0px) scale(1)';
        });
    }

    orderButton.addEventListener('click', function () {
        if (!activeWatch) return;
        const qty = Math.min(maxQuantity(), Math.max(1, parseInt(byId('modal_qty_input').value) || 1));
        const item = lineItem(qty);
        if (!item) return;
        window.dispatchEvent(new CustomEvent('poricroma:order-now', { detail: { watch: activeWatch, item: item } }));
    });
    window.addEventListener('keydown', function (event) {
        if (zoomOverlay.hidden) return;
        if (event.key === 'ArrowLeft') moveGallery(-1);
        else if (event.key === 'ArrowRight') moveGallery(1);
        else if (event.key === 'Escape') closeZoom();
    });

    // =========================================================================
    // Two-Stage Phone Sheet: Scroll-down reaches top first, scroll-up closes
    // =========================================================================
    function initMobileSheetGestures() {
        const modal = byId('quick_view_modal');
        if (!modal) return null;
        const card = modal.querySelector('.modal-card');
        if (!card) return null;

        let dragHandle = card.querySelector('.modal-drag-handle');
        if (!dragHandle) {
            dragHandle = document.createElement('div');
            dragHandle.className = 'modal-drag-handle';
            dragHandle.setAttribute('aria-hidden', 'true');
            dragHandle.innerHTML = '<span class="modal-drag-pill"></span>';
            card.insertBefore(dragHandle, card.firstChild);
        }

        // Mobile Top Free Space Peek Cue (Up arrow animation)
        let peekCue = modal.querySelector('.modal-peek-cue');
        if (!peekCue) {
            peekCue = document.createElement('button');
            peekCue.type = 'button';
            peekCue.className = 'modal-peek-cue';
            peekCue.id = 'modal_peek_cue';
            peekCue.setAttribute('aria-label', 'Scroll up for more details');
            peekCue.innerHTML = '<svg class="peek-cue-arrow" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="18 15 12 9 6 15"></polyline></svg><span class="peek-cue-text">Scroll up for more details</span>';
            modal.insertBefore(peekCue, card);
        }

        peekCue.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (!isMobile()) return;
            setSheetState('full');
        });

        // Mobile Creative Content Continuation Scrim & Glassy Down Arrow
        // (Only comes when the popup reached the top)
        let scrollIndicator = card.querySelector('.modal-scroll-indicator');
        if (!scrollIndicator) {
            scrollIndicator = document.createElement('button');
            scrollIndicator.type = 'button';
            scrollIndicator.className = 'modal-scroll-indicator is-hidden';
            scrollIndicator.id = 'modal_scroll_indicator';
            scrollIndicator.setAttribute('aria-label', 'Scroll down for specifications');
            scrollIndicator.innerHTML = '<svg class="glassy-down-arrow" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"></polyline></svg>';
            card.appendChild(scrollIndicator);
        } else {
            scrollIndicator.classList.add('is-hidden');
            scrollIndicator.setAttribute('aria-label', 'Scroll down for specifications');
            scrollIndicator.innerHTML = '<svg class="glassy-down-arrow" viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"></polyline></svg>';
        }

        let scrollScrim = card.querySelector('.modal-scroll-scrim');
        if (!scrollScrim) {
            scrollScrim = document.createElement('div');
            scrollScrim.className = 'modal-scroll-scrim is-hidden';
            scrollScrim.id = 'modal_scroll_scrim';
            scrollScrim.setAttribute('aria-hidden', 'true');
            card.appendChild(scrollScrim);
        } else {
            scrollScrim.classList.add('is-hidden');
        }

        const isMobile = function () {
            return window.innerWidth <= 640;
        };

        function updateScrollIndicator() {
            if (!isMobile() || !scrollIndicator) return;
            // The down arrow indicator will only come when the popup reached the top!
            if (sheetState !== 'full') {
                scrollIndicator.classList.add('is-hidden');
                if (scrollScrim) scrollScrim.classList.add('is-hidden');
                return;
            }
            const grid = card.querySelector('.modal-grid') || card;
            const hasScrolledDown = grid.scrollTop > 24;
            const isNearBottom = (grid.scrollHeight - grid.scrollTop - grid.clientHeight) < 40;

            if (hasScrolledDown || isNearBottom) {
                scrollIndicator.classList.add('is-hidden');
                if (scrollScrim) scrollScrim.classList.add('is-hidden');
            } else {
                scrollIndicator.classList.remove('is-hidden');
                if (scrollScrim) scrollScrim.classList.remove('is-hidden');
            }
        }

        function resetScrollIndicator() {
            if (sheetState === 'full') {
                if (scrollIndicator) scrollIndicator.classList.remove('is-hidden');
                if (scrollScrim) scrollScrim.classList.remove('is-hidden');
            } else {
                if (scrollIndicator) scrollIndicator.classList.add('is-hidden');
                if (scrollScrim) scrollScrim.classList.add('is-hidden');
            }
        }

        // Interactive tap to smoothly glide down to specifications
        scrollIndicator.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (!isMobile()) return;

            if (sheetState === 'peek') {
                setSheetState('full');
            }

            const grid = card.querySelector('.modal-grid') || card;
            const target = card.querySelector('.modal-feature-highlights') || card.querySelector('.spec-quadrant');
            if (target && grid) {
                setTimeout(function () {
                    const targetRect = target.getBoundingClientRect();
                    const gridRect = grid.getBoundingClientRect();
                    const currentScroll = grid.scrollTop;
                    const scrollOffset = (targetRect.top - gridRect.top) + currentScroll - 16;
                    grid.scrollTo({
                        top: Math.max(80, scrollOffset),
                        behavior: 'smooth'
                    });
                }, 80);
            }
        });

        // Toast observer to prevent visual collision
        const toastElem = byId('toast_notification');
        if (toastElem && typeof MutationObserver !== 'undefined') {
            const toastObserver = new MutationObserver(function () {
                if (toastElem.classList.contains('show')) {
                    card.classList.add('is-toast-showing');
                } else {
                    card.classList.remove('is-toast-showing');
                }
            });
            toastObserver.observe(toastElem, { attributes: true, attributeFilter: ['class'] });
        }

        let sheetState = 'peek'; // 'peek' | 'full'
        let touchStartY = 0;
        let touchStartX = 0;
        let touchStartTime = 0;
        let isTracking = false;
        let isPullingDown = false;
        let currentDragY = 0;

        function setSheetState(state) {
            sheetState = state;
            dockMobileActionsRow();
            if (!isMobile()) {
                card.classList.remove('is-sheet-full', 'is-sheet-dragging', 'is-sheet-closing');
                card.style.transform = '';
                return;
            }
            const grid = card.querySelector('.modal-grid') || card;
            if (state === 'full') {
                card.classList.add('is-sheet-full');
                card.classList.remove('is-sheet-dragging', 'is-sheet-closing');
                card.style.transform = '';
                if (peekCue) peekCue.classList.add('is-hidden');
                updateScrollIndicator();
            } else {
                card.classList.remove('is-sheet-full', 'is-sheet-dragging', 'is-sheet-closing');
                card.style.transform = '';
                if (grid) grid.scrollTop = 0;
                card.scrollTop = 0;
                if (peekCue) peekCue.classList.remove('is-hidden');
                resetScrollIndicator();
            }
        }

        function resetToPeek() {
            dockMobileActionsRow();
            if (!isMobile()) return;
            setSheetState('peek');
            const grid = card.querySelector('.modal-grid') || card;
            if (grid) grid.scrollTop = 0;
            card.scrollTop = 0;
            card.style.transform = '';
            card.classList.remove('is-sheet-dragging', 'is-sheet-closing');
            if (peekCue) peekCue.classList.remove('is-hidden');
            resetScrollIndicator();
        }

        function closeSheetWithAnimation() {
            if (card.classList.contains('is-sheet-closing')) return;
            if (peekCue) peekCue.classList.add('is-hidden');
            if (scrollIndicator) scrollIndicator.classList.add('is-hidden');
            if (scrollScrim) scrollScrim.classList.add('is-hidden');
            card.classList.add('is-sheet-closing');
            card.style.transform = 'translateY(100%)';
            if (modal) modal.classList.add('is-closing');
            setTimeout(function () {
                const closeBtn = byId('modal_close_btn');
                if (closeBtn) closeBtn.click();
                card.classList.remove('is-sheet-closing', 'is-sheet-full', 'is-sheet-dragging');
                card.style.transform = '';
                if (modal) modal.classList.remove('is-closing');
                resetToPeek();
            }, 240);
        }

        // Touch Tracking for Peek-to-Full and Pull-to-Dismiss
        card.addEventListener('touchstart', function (e) {
            if (!isMobile() || !modal.classList.contains('active')) return;
            if (e.touches.length !== 1) return;

            touchStartY = e.touches[0].clientY;
            touchStartX = e.touches[0].clientX;
            touchStartTime = Date.now();
            isTracking = true;
            isPullingDown = false;
            currentDragY = 0;
        }, { passive: true });

        card.addEventListener('touchmove', function (e) {
            if (!isTracking || !isMobile() || !modal.classList.contains('active')) return;
            const currentY = e.touches[0].clientY;
            const currentX = e.touches[0].clientX;
            const deltaY = currentY - touchStartY;
            const deltaX = currentX - touchStartX;
            const grid = card.querySelector('.modal-grid') || card;

            // Yield for horizontal photo carousel swipe
            const isOverImage = e.target.closest && e.target.closest('.modal-img-container');
            if (isOverImage && Math.abs(deltaX) > Math.abs(deltaY) * 1.3) {
                return;
            }

            if (sheetState === 'peek') {
                // In peek state:
                // 1. Swiping UP (scrolling down to explore details):
                // Smoothly promote sheet to full height!
                if (deltaY < -6) {
                    setSheetState('full');
                    touchStartY = currentY;
                    return;
                }
                // 2. Swiping DOWN (pulling down to close):
                if (deltaY > 8) {
                    isPullingDown = true;
                    currentDragY = Math.max(0, deltaY - 8);
                    card.classList.add('is-sheet-dragging');
                    card.style.transform = 'translateY(' + currentDragY + 'px)';
                    if (e.cancelable) e.preventDefault();
                }
            } else if (sheetState === 'full') {
                // In full state:
                // If at the very top of content (scrollTop <= 0) and dragging DOWN:
                // Pull down to close!
                if (grid.scrollTop <= 0 && deltaY > 10) {
                    isPullingDown = true;
                    currentDragY = Math.max(0, deltaY - 10);
                    card.classList.add('is-sheet-dragging');
                    card.style.transform = 'translateY(' + currentDragY + 'px)';
                    if (e.cancelable) e.preventDefault();
                } else if (grid.scrollTop > 0) {
                    isPullingDown = false;
                    card.style.transform = '';
                    card.classList.remove('is-sheet-dragging');
                }
            }
        }, { passive: false });

        card.addEventListener('touchend', function () {
            if (!isTracking) return;
            isTracking = false;

            if (isPullingDown) {
                card.classList.remove('is-sheet-dragging');
                const elapsed = Math.max(1, Date.now() - touchStartTime);
                const velocity = currentDragY / elapsed;

                const threshold = sheetState === 'peek' ? 50 : 75;
                if (currentDragY > threshold || velocity > 0.35) {
                    closeSheetWithAnimation();
                } else {
                    card.style.transition = 'transform 0.22s cubic-bezier(0.16, 1, 0.3, 1)';
                    card.style.transform = '';
                    setTimeout(function () {
                        card.style.transition = '';
                    }, 220);
                }
                isPullingDown = false;
                currentDragY = 0;
            }
        }, { passive: true });

        card.addEventListener('touchcancel', function () {
            if (isPullingDown) {
                card.classList.remove('is-sheet-dragging');
                card.style.transform = '';
                isPullingDown = false;
            }
            isTracking = false;
        });

        // Wheel interaction on phone emulation or laptop trackpad
        card.addEventListener('wheel', function (e) {
            if (!isMobile() || !modal.classList.contains('active')) return;
            const grid = card.querySelector('.modal-grid') || card;

            if (sheetState === 'peek') {
                if (e.deltaY > 5) {
                    // Scrolling down -> reach top of screen first!
                    e.preventDefault();
                    setSheetState('full');
                } else if (e.deltaY < -15) {
                    // Scrolling up in peek -> close!
                    e.preventDefault();
                    closeSheetWithAnimation();
                }
            } else if (sheetState === 'full') {
                if (grid.scrollTop <= 0 && e.deltaY < -20) {
                    // Scrolling up when at top -> close!
                    e.preventDefault();
                    closeSheetWithAnimation();
                }
            }
        }, { passive: false });

        // Tap on drag handle: in peek, expands to full; in full, closes!
        dragHandle.addEventListener('click', function (e) {
            e.stopPropagation();
            if (!isMobile()) return;
            if (sheetState === 'peek') {
                setSheetState('full');
            } else {
                closeSheetWithAnimation();
            }
        });

        // Safe fallback: if native scroll starts while in peek, promote immediately to full!
        const scrollTarget = card.querySelector('.modal-grid') || card;
        scrollTarget.addEventListener('scroll', function () {
            if (isMobile() && sheetState === 'peek' && scrollTarget.scrollTop > 2) {
                setSheetState('full');
            }
            updateScrollIndicator();
        }, { passive: true });

        // Window resize
        window.addEventListener('resize', function () {
            dockMobileActionsRow();
            if (!isMobile()) {
                card.classList.remove('is-sheet-full', 'is-sheet-dragging', 'is-sheet-closing');
                card.style.transform = '';
                if (peekCue) peekCue.classList.add('is-hidden');
            } else {
                if (sheetState === 'peek' && peekCue) {
                    peekCue.classList.remove('is-hidden');
                }
            }
            updateScrollIndicator();
        }, { passive: true });

        return {
            resetToPeek: resetToPeek,
            setSheetState: setSheetState,
            closeSheetWithAnimation: closeSheetWithAnimation
        };
    }

    // Auto-init sheet gestures
    getSheetController();

    window.PoricromaModalEnhancements = {
        open: open,
        lineItem: lineItem,
        maxQuantity: maxQuantity,
        syncOrderStripState: syncOrderStripState,
        activeVariantKey: function () { return cartVariantKey(activeVariant); },
        sheetController: getSheetController
    };
})();
