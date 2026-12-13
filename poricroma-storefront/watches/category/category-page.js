(function () {
  'use strict';

  const params = new URLSearchParams(window.location.search);
  function slugFromPath() {
    const m = String(location.pathname || '').toLowerCase().match(/\/(?:home\/cat(?:e|a)gories|watch\/catagory|watches\/category|categories)\/([^\/]+)\/?$/);
    if (!m) return '';
    const seg = decodeURIComponent(m[1] || '').trim();
    if (!seg || seg === 'index.html') return '';
    return seg.replace(/\.html$/, '');
  }
  const requestedSlug = (params.get('cat') || params.get('category') || slugFromPath() || '').trim().toLowerCase();
  const state = {
    config: null,
    watches: [],
    all: [],
    filters: { colors: [] },
    cardsLimit: 12,
  };

  function escapeHtml(value) {
    return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
    });
  }

  function slugify(v) { return String(v || '').trim().toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, ''); }

  function watchSlug(watch) {
    const text = String((watch && (watch.name || watch.ref || watch.id)) || '');
    return slugify(text) || 'watch';
  }

  function isWatchOutOfStock(w) {
    if (!w) return true;
    if (w.in_stock === false || w.inStock === false || w.stockState === 'out_of_stock') return true;
    if (w.in_stock !== undefined && w.in_stock !== null && Number(w.in_stock) === 0) return true;
    return false;
  }

  function getCart() {
    try {
      const parsed = JSON.parse(localStorage.getItem('poricroma_cart') || '[]');
      return Array.isArray(parsed) ? parsed : [];
    } catch (_) { return []; }
  }
  function updateCartBadge() {
    const count = getCart().reduce((s, i) => s + (Number(i.quantity) || 1), 0);
    const badge = document.getElementById('cart_count');
    if (badge) { badge.textContent = String(count); badge.style.display = count > 0 ? 'inline-flex' : 'none'; }
  }

  async function fetchJson(url) {
    const res = await fetch(url, { cache: 'no-store' });
    if (!res.ok) throw new Error('HTTP ' + res.status);
    return res.json();
  }

  function pickCategory(categories) {
    const enabled = (categories || []).filter(c => c && c.enabled !== false);
    if (!enabled.length) return null;
    if (!requestedSlug) return enabled[0];
    return enabled.find(c => slugify(c.slug) === requestedSlug || slugify(c.id) === requestedSlug || slugify(c.name) === requestedSlug) || enabled[0];
  }

  function watchMatchesCategory(watch, cat) {
    if (!watch || !cat) return false;
    const catSlug = slugify(cat.slug || cat.id || cat.name);
    const watchBrand = slugify(watch.brand);
    if (watchBrand === catSlug) return true;
    const rawCats = Array.isArray(watch.category) ? watch.category : Array.isArray(watch.categories) ? watch.categories : [];
    const cats = rawCats.map(slugify);
    if (cats.includes(catSlug)) return true;
    const matchVal = slugify(cat.matchValue || '');
    if (matchVal && (watchBrand === matchVal || cats.includes(matchVal))) return true;
    if (String(cat.matchType || '').toLowerCase() === 'query' && cat.matchValue) {
      const hay = [watch.name, watch.brand, watch.series, watch.ref, watch.short_spec, watch.shortSpec].join(' ').toLowerCase();
      return hay.includes(String(cat.matchValue || '').toLowerCase());
    }
    return false;
  }

  function formatPrice(value) { return '৳' + Number(value || 0).toLocaleString('en-US'); }

  function getBadgeClass(w) {
    const type = String(w.badge_type || w.badgeType || '').toLowerCase();
    if (type === 'new') return 'new';
    if (type === 'soldout') return 'sold-out';
    if (type === 'limited') return 'limited';
    return 'bestseller';
  }

  function renderGrid(watches) {
    const grid = document.getElementById('watches_grid');
    const noRes = document.getElementById('no_results');
    const visible = document.getElementById('visible_count');
    const loadMoreBtn = document.getElementById('load_more_btn');
    if (visible) visible.textContent = String(watches.length);
    if (!grid) return;

    if (!watches.length) {
      grid.innerHTML = '';
      if (loadMoreBtn) loadMoreBtn.hidden = true;
      if (noRes) noRes.style.display = 'block';
      return;
    }
    if (noRes) noRes.style.display = 'none';

    grid.innerHTML = watches.slice(0, state.cardsLimit).map(w => {
      const variantImgs = Array.isArray(w.variants)
        ? w.variants.flatMap(v => (Array.isArray(v && v.images) ? v.images : (v && v.swatchImage ? [v.swatchImage] : [])))
        : [];
      const resolveWatchImg = (src) => {
        const s = String(src || '').trim();
        if (!s) return '';
        if (s.startsWith('/') || /^https?:\/\//i.test(s) || s.startsWith('data:') || s.startsWith('blob:')) return s;
        return '/watches/' + s.replace(/^\.?\//, '');
      };
      const cardImages = Array.from(new Set(
        [w.image, ...(Array.isArray(w.gallery) ? w.gallery : []), ...variantImgs]
          .map(resolveWatchImg)
          .filter(Boolean)
      ));
      const slideImages = cardImages.length ? cardImages : ['/watches/images/watch-classic.jpg'];
      const slidesHtml = slideImages.map((src, idx) => `<div class="carousel-slide"><img src="${escapeHtml(src)}" alt="${escapeHtml(w.name || 'Watch')}" loading="${idx === 0 ? 'eager' : 'lazy'}" decoding="async" onerror="this.onerror=null;this.src='/watches/images/watch-classic.jpg';"></div>`).join('');
      const dotsHtml = slideImages.length > 1
        ? `<div class="carousel-dots" role="tablist" aria-label="Select photo">${slideImages.map((_, i) => `<button type="button" class="carousel-dot${i === 0 ? ' is-active' : ''}" data-index="${i}" role="tab" aria-selected="${i === 0 ? 'true' : 'false'}" aria-label="Photo ${i + 1} of ${slideImages.length}"></button>`).join('')}</div>`
        : '';
      const badgeText = String(w.badge || w.demand_badge || '').trim();
      const showBadge = badgeText && !/slow\s*mover/i.test(badgeText);
      const orig = Number(w.original_price || w.originalPrice || 0);
      const price = Number(w.price || 0);
      const showDiscount = !w.demoOnly && orig > price && price > 0;
      const discountPct = showDiscount ? Math.round(((orig - price) / orig) * 100) : 0;
      const out = isWatchOutOfStock(w);
      const specText = String(w.short_spec || w.shortSpec || '').trim();
      const brandLabel = String(w.brand || w.series || 'PORICROMA').toUpperCase();
      const href = `/watches/${watchSlug(w)}`;
      return `<article class="watch-card" data-id="${escapeHtml(w.id)}">
        <div class="watch-media" role="region" aria-roledescription="carousel" aria-label="${escapeHtml(w.name || 'Watch')} photo gallery">
          <div class="watch-badge-stack">
            ${showBadge ? `<span class="watch-badge-pill">${escapeHtml(badgeText)}</span>` : `<span></span>`}
            ${showDiscount ? `<span class="card-discount-tag">-${discountPct}%</span>` : ''}
          </div>
          <div class="carousel-track">${slidesHtml}</div>
          ${dotsHtml}
        </div>
        <div class="watch-content">
          <span class="watch-brand-kicker">${escapeHtml(brandLabel)}</span>
          <h3 class="watch-title"><a class="watch-product-link" href="${escapeHtml(href)}">${escapeHtml(w.name || 'Watch')}</a></h3>
          ${specText ? `<p class="watch-meta">${escapeHtml(specText)}</p>` : ''}
          <div class="watch-footer">
            <div class="watch-price-stack">
              <div class="watch-price" aria-label="Price ${Number(price).toLocaleString('en-US')} BDT">
                <span class="watch-price-value">${formatPrice(price)}</span>
                ${showDiscount ? `<span class="watch-orig-price">${formatPrice(orig)}</span>` : ''}
              </div>
            </div>
            <button type="button" class="add-cart-btn" data-add-id="${escapeHtml(w.id)}" ${w.demoOnly ? 'disabled title="Sample only · not for sale"' : (out ? 'disabled title="Currently out of stock"' : `aria-label="Add ${escapeHtml(w.name || 'watch')} to cart"`)}>
              <span class="add-cart-btn-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                  <path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"></path>
                  <path d="M3 6h18"></path>
                  <path d="M16 10a4 4 0 0 1-8 0"></path>
                </svg>
              </span>
              <span class="add-cart-btn-label">${w.demoOnly ? 'Preview only' : (out ? 'Out of stock' : 'Add to Cart')}</span>
            </button>
          </div>
        </div>
      </article>`;
    }).join('');

    if (loadMoreBtn) {
      loadMoreBtn.hidden = watches.length <= state.cardsLimit;
    }

    grid.querySelectorAll('[data-add-id]').forEach(btn => {
      btn.addEventListener('click', (e) => {
        e.stopPropagation();
        const id = btn.getAttribute('data-add-id');
        const watch = state.watches.find(w => String(w.id) === String(id));
        if (!watch) return;
        addToCart(watch);
      });
    });

    const desktopHover = window.matchMedia('(hover: hover) and (pointer: fine)');
    grid.querySelectorAll('.watch-card').forEach(card => {
      const media = card.querySelector('.watch-media');
      const track = card.querySelector('.carousel-track');
      const slides = track ? Array.from(track.querySelectorAll('.carousel-slide')) : [];
      const dots = Array.from(card.querySelectorAll('.carousel-dot'));
      if (track && slides.length > 1) {
        let baseIndex = 0;
        let currentIndex = 0;
        const goToSlide = targetIndex => {
          currentIndex = (targetIndex + slides.length) % slides.length;
          track.style.transform = `translateX(-${currentIndex * 100}%)`;
          dots.forEach((dot, i) => {
            dot.classList.toggle('is-active', i === currentIndex);
            dot.setAttribute('aria-selected', String(i === currentIndex));
          });
        };
        dots.forEach(dot => dot.addEventListener('click', e => {
          e.stopPropagation();
          baseIndex = Number(dot.dataset.index) || 0;
          goToSlide(baseIndex);
        }));
        if (media) {
          media.addEventListener('pointerenter', e => {
            if (e.pointerType === 'touch' || !desktopHover.matches) return;
            goToSlide((baseIndex + 1) % slides.length);
          });
          media.addEventListener('pointerleave', e => {
            if (e.pointerType === 'touch' || !desktopHover.matches) return;
            goToSlide(baseIndex);
          });
        }
        let startX = 0, startY = 0;
        card.addEventListener('touchstart', e => {
          if (e.touches.length === 1) { startX = e.touches[0].clientX; startY = e.touches[0].clientY; }
        }, { passive: true });
        card.addEventListener('touchend', e => {
          if (e.changedTouches.length !== 1) return;
          const dx = e.changedTouches[0].clientX - startX;
          const dy = e.changedTouches[0].clientY - startY;
          if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy)) {
            baseIndex = (currentIndex + (dx < 0 ? 1 : -1) + slides.length) % slides.length;
            goToSlide(baseIndex);
          } else {
            baseIndex = (currentIndex + 1) % slides.length;
            goToSlide(baseIndex);
          }
        }, { passive: true });
      }

      const goDetails = () => {
        const id = card.getAttribute('data-id');
        const watch = state.watches.find(w => String(w.id) === String(id));
        if (!watch) return;
        const detailsPath = `/watches/${watchSlug(watch)}`;
        if (window.self !== window.top) window.top.location.assign(detailsPath);
        else window.location.assign(detailsPath);
      };

      card.addEventListener('click', (e) => {
        if (e.target.closest('button')) return;
        if (e.target.closest('a')) e.preventDefault();
        goDetails();
      });
      card.setAttribute('tabindex', '0');
      card.addEventListener('keydown', (e) => {
        if ((e.key === 'Enter' || e.key === ' ') && e.target === card) {
          e.preventDefault();
          goDetails();
        }
      });
    });
  }

  function addToCart(watch) {
    if (!watch || watch.demoOnly || isWatchOutOfStock(watch)) return;
    const cart = getCart();
    const existing = cart.find(i => i && String(i.id || i.watchId || '') === String(watch.id) && !i.variantId);
    if (existing) existing.quantity = Math.min(99, (Number(existing.quantity) || 1) + 1);
    else cart.push({
      id: watch.id,
      brand: watch.brand || '',
      name: watch.name,
      ref: watch.ref || watch.id || '',
      price: Number(watch.price) || 0,
      image: watch.image || (watch.gallery && watch.gallery[0]) || '/watches/images/watch-classic.jpg',
      variantId: '',
      variantName: 'Standard',
      color: '',
      assurances: watch.assurances || (watch.specs && watch.specs.assurances) || { genuine: true, warranty: true, cod: true },
      quantity: 1
    });
    localStorage.setItem('poricroma_cart', JSON.stringify(cart));
    window.dispatchEvent(new CustomEvent('poricroma:cart-add', {
      detail: { itemId: watch.id, variantId: '', quantity: 1, value: Math.round(Number(watch.price) || 0) }
    }));
    updateCartBadge();
    showToast({ prefix: 'Added 1x "', product: watch.name || 'Watch', suffix: '" to cart' });
  }

  let toastTimer = null;
  function showToast(msg) {
    const t = document.getElementById('toast_notification');
    const tx = document.getElementById('toast_text');
    if (tx) {
      if (typeof msg === 'string') {
        tx.textContent = msg;
        tx.removeAttribute('title');
      } else {
        const full = `${msg.prefix || ''}${msg.product || ''}${msg.suffix || ''}`;
        const product = document.createElement('strong');
        product.className = 'toast-product' + (String(msg.product || '').length > 32 ? ' is-long' : '');
        product.textContent = msg.product || '';
        product.title = msg.product || '';
        tx.replaceChildren(
          document.createTextNode(msg.prefix || ''),
          product,
          document.createTextNode(msg.suffix || '')
        );
        tx.title = full;
      }
    }
    if (t) {
      t.classList.add('show');
      clearTimeout(toastTimer);
      toastTimer = setTimeout(() => t.classList.remove('show'), 3500);
    }
  }

  const selectedBrands=new Set(), selectedStraps=new Set(), selectedColors=new Set();
  let minP=100, maxP=10000, maxCap=10000;
  function normId(v){return String(v||'').trim().toLowerCase().replace(/[^a-z0-9]+/g,'-').replace(/^-|-$/g,'');}
  function watchStraps(w){ const vals=[]; [w.strap,w.band,w.strap_type,w.short_spec,w.shortSpec].forEach(v=>v&&vals.push(v)); (w.specs&&w.specs.strap)&&vals.push(w.specs.strap); return vals.map(normId); }
  function watchColors(w){ const vals=[]; (Array.isArray(w.colors)?w.colors:[]).forEach(c=>vals.push(c.id||c.label||c.name||c)); (Array.isArray(w.variants)?w.variants:[]).forEach(v=>vals.push(v.color||v.label||v.name)); return vals.map(normId); }
  function renderPills() {
    const colorHexLookup = {};
    (state.filters.colors || []).forEach(c => {
      if (c && c.id && /^#[0-9a-fA-F]{3,8}$/.test(c.hex || '')) colorHexLookup[c.id] = c.hex;
    });
    const mk = (id, opts, set, isColor) => {
      const el = document.getElementById(id);
      if (!el) return;
      el.innerHTML = opts.map(o => {
        const dot = isColor ? `<span class="color-swatch-dot" style="background-color: ${escapeHtml(colorHexLookup[o.id] || '#9ca3af')}"></span>` : '';
        return `<button type="button" class="filter-pill ${isColor ? 'color-pill' : ''} ${set.has(o.id) ? 'active' : ''}" data-id="${escapeHtml(o.id)}">${dot}${escapeHtml(o.label || o.id)}</button>`;
      }).join('');
      el.querySelectorAll('.filter-pill').forEach(b => b.addEventListener('click', () => {
        const v = b.dataset.id;
        set.has(v) ? set.delete(v) : set.add(v);
        renderPills();
        renderActiveTags();
        applySortFilter();
      }));
    };
    const brands = [...new Set(state.watches.map(w => normId(w.brand)).filter(Boolean))].map(id => ({ id, label: id.replace(/\b\w/g, m => m.toUpperCase()) }));
    const straps = [...new Set(state.watches.flatMap(watchStraps).filter(Boolean))].map(id => ({ id, label: id.replace(/\b\w/g, m => m.toUpperCase()) }));
    const colors = [...new Set(state.watches.flatMap(watchColors).filter(Boolean))].map(id => ({ id, label: id.replace(/\b\w/g, m => m.toUpperCase()) }));
    mk('brand_pills', brands, selectedBrands, false);
    mk('strap_pills', straps, selectedStraps, false);
    mk('color_pills', colors, selectedColors, true);
  }
  function renderActiveTags() {
    const bar = document.getElementById('active_filters_bar');
    const list = document.getElementById('active_tags_list');
    if (!bar || !list) return;
    const q = (document.getElementById('watch_search_input')?.value || '').trim();
    const hasPrice = minP > 100 || maxP < maxCap;
    const tags = [];
    if (q) tags.push(`<span class="active-tag">"${escapeHtml(q)}"<span class="tag-remove" data-rm-type="search">&times;</span></span>`);
    selectedBrands.forEach(id => tags.push(`<span class="active-tag">${escapeHtml(id)}<span class="tag-remove" data-rm-type="brand" data-rm-id="${escapeHtml(id)}">&times;</span></span>`));
    selectedStraps.forEach(id => tags.push(`<span class="active-tag">${escapeHtml(id)}<span class="tag-remove" data-rm-type="strap" data-rm-id="${escapeHtml(id)}">&times;</span></span>`));
    selectedColors.forEach(id => tags.push(`<span class="active-tag">${escapeHtml(id)}<span class="tag-remove" data-rm-type="color" data-rm-id="${escapeHtml(id)}">&times;</span></span>`));
    if (hasPrice) tags.push(`<span class="active-tag">${formatPrice(minP)} – ${formatPrice(maxP)}<span class="tag-remove" data-rm-type="price">&times;</span></span>`);
    bar.style.display = tags.length ? 'flex' : 'none';
    list.innerHTML = tags.join('');
    list.querySelectorAll('.tag-remove').forEach(btn => btn.addEventListener('click', () => {
      const t = btn.getAttribute('data-rm-type');
      const v = btn.getAttribute('data-rm-id');
      if (t === 'search') {
        const s = document.getElementById('watch_search_input');
        const c = document.getElementById('clear_search_btn');
        if (s) s.value = '';
        if (c) c.style.display = 'none';
      } else if (t === 'brand') selectedBrands.delete(v);
      else if (t === 'strap') selectedStraps.delete(v);
      else if (t === 'color') selectedColors.delete(v);
      else if (t === 'price') syncPrice();
      renderPills();
      renderActiveTags();
      applySortFilter();
    }));
  }
  function syncPrice() {
    const prices = state.watches.map(w => Number(w.price || 0)).filter(Number.isFinite);
    maxCap = Math.max(10000, Math.ceil((Math.max(0, ...prices)) / 1000) * 1000);
    minP = 100; maxP = maxCap;
    ['price_min_slider', 'price_max_slider'].forEach(id => { const el = document.getElementById(id); if (el) { el.min = '100'; el.max = String(maxCap); el.step = '100'; } });
    const a = document.getElementById('price_min_slider'), b = document.getElementById('price_max_slider');
    if (a) a.value = '100'; if (b) b.value = String(maxCap);
    updatePriceUI();
  }
  function updatePriceUI() {
    const a = document.getElementById('price_min_label'), b = document.getElementById('price_max_label');
    if (a) a.textContent = formatPrice(minP);
    if (b) b.textContent = formatPrice(maxP);
    const ctrl = document.getElementById('price_range_control');
    if (ctrl) {
      const range = Math.max(1, maxCap - 100);
      ctrl.style.setProperty('--range-start', (((minP - 100) / range) * 100) + '%');
      ctrl.style.setProperty('--range-end', (((maxP - 100) / range) * 100) + '%');
    }
  }
  function applySortFilter(resetLimit = true) {
    if (resetLimit) state.cardsLimit = 12;
    const q = (document.getElementById('watch_search_input')?.value || '').trim().toLowerCase();
    const clr = document.getElementById('clear_search_btn');
    if (clr) clr.style.display = q ? 'block' : 'none';
    renderActiveTags();
    const sort = document.getElementById('sort_select')?.value || 'featured';
    let list = state.watches.filter(w => {
      if (q && ![w.name, w.brand, w.ref, w.series, w.short_spec, w.shortSpec].join(' ').toLowerCase().includes(q)) return false;
      if (selectedBrands.size && !selectedBrands.has(normId(w.brand))) return false;
      if (selectedStraps.size && !watchStraps(w).some(id => selectedStraps.has(id))) return false;
      if (selectedColors.size && !watchColors(w).some(id => selectedColors.has(id))) return false;
      const p = Number(w.price || 0); if (p < minP || p > maxP) return false;
      return true;
    });
    if (sort === 'price-asc') list.sort((a, b) => Number(a.price) - Number(b.price));
    else if (sort === 'price-desc') list.sort((a, b) => Number(b.price) - Number(a.price));
    else if (sort === 'name-asc') list.sort((a, b) => String(a.name || '').localeCompare(String(b.name || '')));
    else if (sort === 'least-sold') list.sort((a, b) => (Number(b.sales_rank || 0) - Number(a.sales_rank || 0)));
    else list.sort((a, b) => (Number(a.sales_rank || 99999) - Number(b.sales_rank || 99999)));
    state.filtered = list;
    renderGrid(list);
  }

  function setCategoryHeader(cat) {
    const name = cat ? cat.name : 'Category';
    document.title = 'Poricroma - ' + name;
    const t = document.getElementById('category_title');
    const d = document.getElementById('category_desc');
    const c = document.getElementById('crumb_name');
    if (t) t.textContent = name;
    if (d) d.textContent = (cat && cat.description) ? cat.description : 'Browse watches in this category.';
    if (c) c.textContent = name;
  }

  function openQuickView(watch) {
    const modal = document.getElementById('quick_view_modal');
    if (!modal) return;
    const rawImg = String(watch.image || (watch.gallery && watch.gallery[0]) || '').trim();
    document.getElementById('modal_watch_img').src = (!rawImg || rawImg.startsWith('/') || /^https?:\/\//i.test(rawImg) || rawImg.startsWith('data:') || rawImg.startsWith('blob:'))
      ? rawImg
      : '/watches/' + rawImg.replace(/^\.?\//, '');
    document.getElementById('modal_watch_name').textContent = watch.name || '';
    document.getElementById('modal_watch_series').textContent = watch.series || watch.brand || '';
    document.getElementById('modal_watch_ref').textContent = 'Ref. ' + (watch.ref || watch.id || '');
    document.getElementById('modal_watch_price').textContent = formatPrice(watch.price);
    const orig = Number(watch.original_price || watch.originalPrice || 0);
    const op = document.getElementById('modal_orig_price');
    const db = document.getElementById('modal_discount_badge');
    if (orig > Number(watch.price)) { op.style.display=''; op.textContent=formatPrice(orig); db.style.display=''; db.textContent='SAVE '+Math.round(((orig-watch.price)/orig)*100)+'%'; }
    else { op.style.display='none'; db.style.display='none'; }
    const specs = watch.specs || {};
    document.getElementById('spec_brand').textContent = watch.brand || '-';
    document.getElementById('spec_case').textContent = specs.case || specs.case_size || '-';
    document.getElementById('spec_thickness').textContent = specs.thickness || '-';
    document.getElementById('spec_crystal').textContent = specs.crystal || '-';
    document.getElementById('spec_dial').textContent = specs.dial || '-';
    document.getElementById('spec_line').textContent = watch.short_spec || watch.shortSpec || '';
    modal.classList.add('active'); modal.setAttribute('aria-hidden','false');
    document.body.style.overflow = 'hidden';
    const addBtn = document.getElementById('modal_add_btn');
    addBtn.onclick = () => { addToCart(watch); };
    const orderBtn = document.getElementById('modal_order_btn');
    orderBtn.onclick = () => { addToCart(watch); window.location.href = '/order/'; };
  }

  function closeQuickView() {
    const modal = document.getElementById('quick_view_modal');
    if (!modal) return;
    modal.classList.remove('active'); modal.setAttribute('aria-hidden','true'); document.body.style.overflow = '';
  }

  async function init() {
    updateCartBadge();
    window.addEventListener('storage', e => { if (e.key === 'poricroma_cart') updateCartBadge(); });

    const hamburger = document.getElementById('hamburger');
    const nav = document.getElementById('otherpages');
    if (hamburger && nav) {
      const setNav = (open) => { hamburger.classList.toggle('active', open); nav.classList.toggle('active', open); hamburger.setAttribute('aria-expanded', String(open)); };
      hamburger.addEventListener('click', () => setNav(!nav.classList.contains('active')));
      document.addEventListener('click', e => { if (!nav.contains(e.target) && !hamburger.contains(e.target)) setNav(false); });
    }

    document.getElementById('modal_close_btn')?.addEventListener('click', closeQuickView);
    document.getElementById('quick_view_modal')?.addEventListener('click', e => { if (e.target.id === 'quick_view_modal') closeQuickView(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape') closeQuickView(); });

    const filtersCard = document.getElementById('filters_card');
    const filterToggleBtn = document.getElementById('mobile_filter_toggle_btn');
    const filterCloseBtn = document.getElementById('m_filters_close_btn');
    const setFiltersOpen = (open) => {
      if (!filtersCard) return;
      filtersCard.classList.toggle('mobile-open', open);
      if (filterToggleBtn) filterToggleBtn.setAttribute('aria-expanded', String(open));
    };
    filterToggleBtn?.addEventListener('click', (e) => {
      e.stopPropagation();
      setFiltersOpen(!filtersCard.classList.contains('mobile-open'));
    });
    filterCloseBtn?.addEventListener('click', () => setFiltersOpen(false));
    document.addEventListener('click', (e) => {
      if (filtersCard && filtersCard.classList.contains('mobile-open') && !filtersCard.contains(e.target)) {
        setFiltersOpen(false);
      }
    });
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && filtersCard && filtersCard.classList.contains('mobile-open')) setFiltersOpen(false);
    });

    document.getElementById('load_more_btn')?.addEventListener('click', () => {
      state.cardsLimit += 12;
      renderGrid(state.filtered || state.watches);
    });

    document.getElementById('clear_search_btn')?.addEventListener('click', () => {
      const s = document.getElementById('watch_search_input');
      if (s) { s.value = ''; s.focus(); }
      applySortFilter();
    });
    document.getElementById('watch_search_input')?.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' && window.matchMedia('(max-width: 600px)').matches) {
        e.preventDefault();
        e.target.blur();
      }
    });
    document.getElementById('watch_search_input')?.addEventListener('input', () => applySortFilter());
    document.getElementById('sort_select')?.addEventListener('change', () => applySortFilter());
    document.getElementById('reset_filter_btn')?.addEventListener('click', () => { const s=document.getElementById('watch_search_input'); if(s) s.value=''; selectedBrands.clear();selectedStraps.clear();selectedColors.clear();syncPrice();renderPills();applySortFilter(); });
    const pmin=document.getElementById('price_min_slider'), pmax=document.getElementById('price_max_slider');
    const onPrice=()=>{minP=Math.min(Number(pmin.value),Number(pmax.value)-100);maxP=Math.max(Number(pmax.value),Number(pmin.value)+100);pmin.value=String(minP);pmax.value=String(maxP);updatePriceUI();applySortFilter();};
    pmin?.addEventListener('input',onPrice); pmax?.addEventListener('input',onPrice);
    document.getElementById('clear_all_filters_btn')?.addEventListener('click',()=>{ const s=document.getElementById('watch_search_input'); if(s) s.value=''; selectedBrands.clear();selectedStraps.clear();selectedColors.clear();syncPrice();renderPills();applySortFilter(); });

    try {
      const [catData, watchData, filterData] = await Promise.all([
        fetchJson('/api/categories'),
        fetchJson('/api/catalog'),
        fetchJson('/api/filters').catch(() => ({ filters: { colors: [] } }))
      ]);
      const categories = catData.categories || catData || [];
      const cat = pickCategory(categories);
      setCategoryHeader(cat);
      state.config = cat;
      state.filters = (filterData && filterData.filters) ? filterData.filters : { colors: [] };
      state.all = (watchData.watches || watchData.catalog || watchData || []).filter(Boolean);
      state.watches = cat ? state.all.filter(w => watchMatchesCategory(w, cat)) : state.all;
      syncPrice(); renderPills(); applySortFilter();
    } catch (e) {
      console.error('Category page load failed', e);
      setCategoryHeader(null);
      renderGrid([]);
    }
  }

  async function refreshLive(){
    try {
      const [catData, watchData, filterData] = await Promise.all([
        fetchJson('/api/categories'),
        fetchJson('/api/catalog'),
        fetchJson('/api/filters').catch(() => null)
      ]);
      const categories = catData.categories || catData || [];
      const cat = pickCategory(categories);
      setCategoryHeader(cat);
      state.config = cat;
      if (filterData && filterData.filters) state.filters = filterData.filters;
      state.all = (watchData.watches || watchData.catalog || watchData || []).filter(Boolean);
      state.watches = cat ? state.all.filter(w => watchMatchesCategory(w, cat)) : state.all;
      syncPrice(); renderPills(); applySortFilter();
    } catch(_) {}
  }
  window.addEventListener('storage', e=>{ if(e.key==='poricroma_categories_sync' || e.key==='poricroma_catalog_sync' || e.key==='poricroma_filter_config') refreshLive(); });
  if(window.BroadcastChannel){ try{ const bc=new BroadcastChannel('poricroma_sync'); bc.onmessage=e=>{ if(e.data && (e.data.type==='CATEGORIES_UPDATED' || e.data.type==='CATALOG_UPDATED' || e.data.type==='FILTERS_UPDATED')) refreshLive(); }; }catch(_){} }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
