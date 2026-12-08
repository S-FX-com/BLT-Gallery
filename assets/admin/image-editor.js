/**
 * BLT Gallery – rotate / crop tools for the admin "Edit image" dialog.
 *
 * Vanilla JS, no build step. Exposes window.BltGalleryImageEditor:
 *   - geometry: pure helpers (no DOM), shared rules with the server.
 *   - create( dialog, img, options ): wires the tools in an open dialog and
 *     returns a controller ({ hasChanges, needsSave, isCropping, payload,
 *     destroy }).
 *
 * Nothing here changes the image: the dialog's Save button sends payload()
 * to POST /galleries/{gid}/images/{id}/edit, which renders the edit from the
 * untouched original (see src/Core/ImageEditor.php).
 *
 * Edit state, as stored on the server:
 *   rotate – clockwise degrees: 0, 90, 180, 270, applied first;
 *   crop   – null, or { x, y, w, h } as fractions (0–1) of the ROTATED image.
 * The preview draws the original exactly that way. Browsers apply a photo's
 * EXIF orientation when drawing it, as the server does before rotating, so
 * what is shown is what gets saved.
 */
( function ( root ) {
	'use strict';

	/** Smallest crop side in image pixels — ImageEditor::MIN_CROP_PX. */
	const MIN_CROP_PX = 10;

	/** Smallest crop box on screen, so its handles stay usable. */
	const MIN_CROP_CSS = 24;

	const EPS = 0.0001;

	const ASPECTS = {
		free: null,
		original: 'original',
		'1:1': 1,
		'4:3': 4 / 3,
		'3:4': 3 / 4,
		'16:9': 16 / 9,
	};

	// ------------------------------------------------------------------
	// Geometry (pure)
	// ------------------------------------------------------------------

	const clamp = ( n, lo, hi ) => Math.min( hi, Math.max( lo, n ) );
	const round6 = ( n ) => Math.round( n * 1e6 ) / 1e6;

	const geometry = {
		MIN_CROP_PX,

		/** Size of a W×H image after a clockwise rotation. */
		rotatedSize( w, h, rotate ) {
			return rotate % 180 ? { w: h, h: w } : { w, h };
		},

		/** Whether a crop covers the whole frame (i.e. is no crop). */
		isFull( crop ) {
			return ! crop || ( crop.x <= EPS && crop.y <= EPS && crop.w >= 1 - EPS && crop.h >= 1 - EPS );
		},

		/** Clamp + round a crop; null when it covers the whole frame. */
		normalize( crop ) {
			if ( ! crop ) {
				return null;
			}
			const x = clamp( crop.x, 0, 1 );
			const y = clamp( crop.y, 0, 1 );
			const out = {
				x: round6( x ),
				y: round6( y ),
				w: round6( clamp( crop.w, 0, 1 - x ) ),
				h: round6( clamp( crop.h, 0, 1 - y ) ),
			};
			return geometry.isFull( out ) ? null : out;
		},

		/**
		 * The same crop after turning the image 90° — so cropping first and
		 * rotating afterwards keeps the same part of the picture.
		 *
		 * @param {number} dir +1 clockwise, -1 counter-clockwise.
		 */
		rotateCrop( crop, dir ) {
			if ( ! crop ) {
				return null;
			}
			const out = dir > 0
				? { x: 1 - crop.y - crop.h, y: crop.x, w: crop.h, h: crop.w }
				: { x: crop.y, y: 1 - crop.x - crop.w, w: crop.h, h: crop.w };
			return geometry.normalize( out );
		},

		/** Pixel rectangle of a crop — ImageEditor::crop_pixels(). */
		cropPixels( crop, w, h ) {
			const x0 = clamp( Math.round( crop.x * w ), 0, w );
			const y0 = clamp( Math.round( crop.y * h ), 0, h );
			const x1 = clamp( Math.round( ( crop.x + crop.w ) * w ), 0, w );
			const y1 = clamp( Math.round( ( crop.y + crop.h ) * h ), 0, h );
			return { x: x0, y: y0, w: x1 - x0, h: y1 - y0 };
		},

		/** Final pixel size of an edit of a W×H original. */
		resultSize( w, h, rotate, crop ) {
			const r = geometry.rotatedSize( w, h, rotate );
			if ( ! crop ) {
				return r;
			}
			const p = geometry.cropPixels( crop, r.w, r.h );
			return { w: p.w, h: p.h };
		},

		/** Move a crop by a fraction of the frame, staying inside it. */
		move( start, dx, dy ) {
			return {
				x: clamp( start.x + dx, 0, 1 - start.w ),
				y: clamp( start.y + dy, 0, 1 - start.h ),
				w: start.w,
				h: start.h,
			};
		},

		/**
		 * The largest crop with a pixel aspect ratio (w/h) that fits a W×H
		 * frame, centred where the current crop is.
		 */
		fitAspect( current, ratio, W, H ) {
			let w = Math.min( W, H * ratio );
			let h = w / ratio;
			if ( h > H ) {
				h = H;
				w = h * ratio;
			}
			const c  = current || { x: 0, y: 0, w: 1, h: 1 };
			const cx = ( c.x + c.w / 2 ) * W;
			const cy = ( c.y + c.h / 2 ) * H;
			const L  = clamp( cx - w / 2, 0, W - w );
			const T  = clamp( cy - h / 2, 0, H - h );
			return { x: L / W, y: T / H, w: w / W, h: h / H };
		},

		/**
		 * Drag a crop handle to a point. Works in pixels of the W×H frame so
		 * an aspect lock (pixel w/h) holds exactly; never leaves the frame,
		 * never goes below minPx, never flips inside out.
		 *
		 * @param {object}      start  Crop when the drag began (fractions).
		 * @param {string}      handle One of n, s, e, w, ne, nw, se, sw.
		 * @param {object}      point  Pointer, as fractions {x, y} of the frame.
		 * @param {number|null} ratio  Locked pixel aspect ratio, or null.
		 */
		resize( start, handle, point, ratio, W, H, minPx ) {
			let L = start.x * W;
			let T = start.y * H;
			let R = ( start.x + start.w ) * W;
			let B = ( start.y + start.h ) * H;
			const px = clamp( point.x, 0, 1 ) * W;
			const py = clamp( point.y, 0, 1 ) * H;
			const n = handle.includes( 'n' );
			const s = handle.includes( 's' );
			const e = handle.includes( 'e' );
			const w = handle.includes( 'w' );
			const min = Math.max( 1, minPx );

			if ( ! ratio ) {
				if ( w ) { L = clamp( px, 0, R - min ); }
				if ( e ) { R = clamp( px, L + min, W ); }
				if ( n ) { T = clamp( py, 0, B - min ); }
				if ( s ) { B = clamp( py, T + min, H ); }
			} else if ( ( n || s ) && ( e || w ) ) {
				// Corner: the opposite corner stays put.
				const ax   = w ? R : L;
				const ay   = n ? B : T;
				const maxW = Math.min( w ? ax : W - ax, ( n ? ay : H - ay ) * ratio );
				let cw     = Math.max( w ? ax - px : px - ax, 0 );
				const ch   = Math.max( n ? ay - py : py - ay, 0 );
				cw = Math.max( cw, ch * ratio );
				cw = clamp( cw, Math.min( Math.max( min, min * ratio ), maxW ), maxW );
				const chh = cw / ratio;
				L = w ? ax - cw : ax;
				R = L + cw;
				T = n ? ay - chh : ay;
				B = T + chh;
			} else if ( e || w ) {
				// Side: the opposite side stays put, height follows, centred.
				const ax   = w ? R : L;
				const cy   = ( T + B ) / 2;
				const maxW = Math.min( w ? ax : W - ax, 2 * Math.min( cy, H - cy ) * ratio );
				const cw   = clamp( w ? ax - px : px - ax, Math.min( Math.max( min, min * ratio ), maxW ), maxW );
				const chh  = cw / ratio;
				L = w ? ax - cw : ax;
				R = L + cw;
				T = cy - chh / 2;
				B = T + chh;
			} else {
				// Top / bottom: width follows, centred.
				const ay   = n ? B : T;
				const cx   = ( L + R ) / 2;
				const maxH = Math.min( n ? ay : H - ay, 2 * Math.min( cx, W - cx ) / ratio );
				const chh  = clamp( n ? ay - py : py - ay, Math.min( Math.max( min, min / ratio ), maxH ), maxH );
				const cw   = chh * ratio;
				T = n ? ay - chh : ay;
				B = T + chh;
				L = cx - cw / 2;
				R = L + cw;
			}

			return { x: L / W, y: T / H, w: ( R - L ) / W, h: ( B - T ) / H };
		},

		sameCrop( a, b ) {
			if ( ! a || ! b ) {
				return ! a && ! b;
			}
			return [ 'x', 'y', 'w', 'h' ].every( ( k ) => Math.abs( a[ k ] - b[ k ] ) < 1e-6 );
		},

		shape( w, h ) {
			if ( w === h ) {
				return 'square';
			}
			return w > h ? 'landscape' : 'portrait';
		},
	};

	// ------------------------------------------------------------------
	// Dialog controller
	// ------------------------------------------------------------------

	/**
	 * @param {HTMLDialogElement} dialog The (reused) Edit image dialog.
	 * @param {object}            img    Image as returned by the REST API.
	 * @param {object}            [opts] { onChange() } — called whenever the
	 *                                   state changes, so the dialog can update its buttons.
	 */
	function create( dialog, img, opts = {} ) {
		const q      = ( sel ) => dialog.querySelector( sel );
		const ac     = new AbortController();
		const signal = { signal: ac.signal };

		const el = {
			stage:    q( '[data-blt-stage]' ),
			canvas:   q( '[data-blt-canvas]' ),
			fallback: q( '#bltgallery-image-modal-thumb' ),
			cropBox:  q( '[data-blt-cropbox]' ),
			dims:     q( '[data-blt-dims]' ),
			note:     q( '[data-blt-note]' ),
			viewTools: q( '[data-blt-tools="view"]' ),
			cropTools: q( '[data-blt-tools="crop"]' ),
			aspect:   q( '[data-blt-aspect]' ),
			reset:    q( '[data-blt-action="reset"]' ),
		};

		const saved = {
			rotate: ( img.edit && img.edit.rotate ) || 0,
			crop:   geometry.normalize( ( img.edit && img.edit.crop ) || null ),
		};

		const state = {
			rotate: saved.rotate,
			crop:   saved.crop,
			mode:   'view',
			draft:  null,
			ratio:  null,
			source: null,
			ow:     0,
			oh:     0,
			legacy: false,
			ready:  false,
		};

		// Set once loading starts; destroy() clears it.
		let source = null;
		// Active pointer drag on the crop box, if any.
		let drag = null;

		const changed = () => typeof opts.onChange === 'function' && opts.onChange();

		const setNote = ( text ) => {
			el.note.textContent = text || '';
			el.note.hidden      = ! text;
		};

		// Reset the shared dialog to a neutral state for this image.
		el.canvas.hidden   = true;
		el.cropBox.hidden  = true;
		el.cropTools.hidden = true;
		el.viewTools.hidden = true;
		el.fallback.hidden = false;
		el.dims.textContent = '';
		el.aspect.value    = 'free';

		if ( ! img.editable ) {
			setNote( 'Rotate and crop are available for JPEG, PNG and WebP images.' );
			return controller();
		}

		const url = ( img.original && img.original.url ) || img.url;
		if ( ! url ) {
			setNote( 'The original image is not available, so it cannot be rotated or cropped.' );
			return controller();
		}

		setNote( 'Loading image…' );

		source = new Image();
		source.decoding = 'async';
		source.addEventListener( 'load', () => {
			if ( signal.signal.aborted ) {
				return;
			}
			// naturalWidth/Height already have the EXIF orientation applied.
			const nw = source.naturalWidth;
			const nh = source.naturalHeight;
			let ow   = ( img.original && img.original.width ) || nw;
			let oh   = ( img.original && img.original.height ) || nh;

			// Rows saved before the 4.0.2 orientation fix recorded sideways
			// dimensions (and sideways thumbnails). Trust what the browser sees.
			if ( nw !== nh && ow !== oh && ( nw > nh ) !== ( ow > oh ) ) {
				[ ow, oh ] = [ oh, ow ];
				state.legacy = ! img.edit;
			}

			state.source = source;
			state.ow     = ow;
			state.oh     = oh;
			state.ready  = true;

			el.fallback.hidden  = true;
			el.canvas.hidden    = false;
			el.viewTools.hidden = false;
			setNote(
				state.legacy
					? 'This photo’s thumbnails were made before the orientation fix and may show sideways. Save to regenerate them upright.'
					: ''
			);
			render();
			changed();
		}, signal );
		source.addEventListener( 'error', () => {
			if ( ! signal.signal.aborted ) {
				setNote( 'The original image could not be loaded, so it cannot be rotated or cropped right now.' );
			}
		}, signal );
		source.src = url;

		// ---- Toolbar ------------------------------------------------------

		dialog.addEventListener( 'click', ( e ) => {
			const btn = e.target.closest( '[data-blt-action]' );
			if ( ! btn || ! state.ready ) {
				return;
			}
			e.preventDefault();

			switch ( btn.dataset.bltAction ) {
				case 'rotate-left':
				case 'rotate-right': {
					const dir    = 'rotate-right' === btn.dataset.bltAction ? 1 : -1;
					state.rotate = ( state.rotate + dir * 90 + 360 ) % 360;
					state.crop   = geometry.rotateCrop( state.crop, dir );
					break;
				}
				case 'crop':
					state.mode  = 'crop';
					state.draft = state.crop ? { ...state.crop } : { x: 0, y: 0, w: 1, h: 1 };
					state.ratio = null;
					el.aspect.value = 'free';
					break;
				case 'apply-crop':
					state.crop  = geometry.normalize( state.draft );
					state.mode  = 'view';
					state.draft = null;
					break;
				case 'cancel-crop':
					state.mode  = 'view';
					state.draft = null;
					break;
				case 'reset':
					state.rotate = 0;
					state.crop   = null;
					break;
			}

			render();
			changed();

			// Keep focus somewhere sensible when the button just clicked hides.
			if ( 'crop' === btn.dataset.bltAction ) {
				el.cropBox.focus();
			} else if ( 'apply-crop' === btn.dataset.bltAction || 'cancel-crop' === btn.dataset.bltAction ) {
				q( '[data-blt-action="crop"]' ).focus();
			}
		}, signal );

		el.aspect.addEventListener( 'change', () => {
			const key = el.aspect.value;
			const r   = geometry.rotatedSize( state.ow, state.oh, state.rotate );
			const val = Object.prototype.hasOwnProperty.call( ASPECTS, key ) ? ASPECTS[ key ] : null;

			state.ratio = 'original' === val ? r.w / r.h : val;
			if ( state.ratio ) {
				state.draft = geometry.fitAspect( state.draft, state.ratio, r.w, r.h );
			}
			render();
		}, signal );

		// ---- Crop box dragging (mouse, pen and touch) ---------------------

		el.cropBox.addEventListener( 'pointerdown', ( e ) => {
			if ( 'crop' !== state.mode || ( 'mouse' === e.pointerType && 0 !== e.button ) ) {
				return;
			}
			e.preventDefault();
			const handle = e.target.closest( '[data-handle]' );
			drag = {
				id:     e.pointerId,
				handle: handle ? handle.dataset.handle : null,
				start:  { ...state.draft },
				from:   pointerFraction( e ),
			};
			el.cropBox.setPointerCapture( e.pointerId );
			el.cropBox.focus( { preventScroll: true } );
		}, signal );

		el.cropBox.addEventListener( 'pointermove', ( e ) => {
			if ( ! drag || e.pointerId !== drag.id ) {
				return;
			}
			const p = pointerFraction( e );
			const r = geometry.rotatedSize( state.ow, state.oh, state.rotate );

			state.draft = drag.handle
				? geometry.resize( drag.start, drag.handle, p, state.ratio, r.w, r.h, minCropPx() )
				: geometry.move( drag.start, p.x - drag.from.x, p.y - drag.from.y );
			placeCropBox();
			showDims();
		}, signal );

		const endDrag = ( e ) => {
			if ( drag && e.pointerId === drag.id ) {
				drag = null;
			}
		};
		el.cropBox.addEventListener( 'pointerup', endDrag, signal );
		el.cropBox.addEventListener( 'pointercancel', endDrag, signal );

		// Keyboard: arrows move the box, Shift + arrows resize it.
		el.cropBox.addEventListener( 'keydown', ( e ) => {
			const step = { ArrowLeft: [ -1, 0 ], ArrowRight: [ 1, 0 ], ArrowUp: [ 0, -1 ], ArrowDown: [ 0, 1 ] }[ e.key ];
			if ( ! step || 'crop' !== state.mode ) {
				if ( 'Enter' === e.key && 'crop' === state.mode ) {
					e.preventDefault();
					q( '[data-blt-action="apply-crop"]' ).click();
				}
				return;
			}
			e.preventDefault();
			const d = 0.01;
			const r = geometry.rotatedSize( state.ow, state.oh, state.rotate );
			const s = state.draft;
			state.draft = e.shiftKey
				? geometry.resize( s, 'se', { x: s.x + s.w + step[ 0 ] * d, y: s.y + s.h + step[ 1 ] * d }, state.ratio, r.w, r.h, minCropPx() )
				: geometry.move( s, step[ 0 ] * d, step[ 1 ] * d );
			placeCropBox();
			showDims();
		}, signal );

		root.addEventListener( 'resize', () => state.ready && render(), signal );

		// The stage can change size without the window resizing (browser
		// zoom, scrollbars, a toolbar wrapping, the dialog switching to its
		// stacked layout): refit the preview whenever it does.
		if ( root.ResizeObserver ) {
			const observer = new root.ResizeObserver( () => state.ready && render() );
			observer.observe( el.stage );
			ac.signal.addEventListener( 'abort', () => observer.disconnect() );
		}

		// ---- Rendering ----------------------------------------------------

		/** Current canvas box within the stage, in CSS pixels. */
		let view = { left: 0, top: 0, width: 0, height: 0 };

		function pointerFraction( e ) {
			const rect = el.canvas.getBoundingClientRect();
			return {
				x: ( e.clientX - rect.left ) / rect.width,
				y: ( e.clientY - rect.top ) / rect.height,
			};
		}

		/** Minimum crop side in image pixels: server rule, or a usable box. */
		function minCropPx() {
			const r = geometry.rotatedSize( state.ow, state.oh, state.rotate );
			const scale = view.width ? r.w / view.width : 1;
			return Math.min( Math.max( MIN_CROP_PX, MIN_CROP_CSS * scale ), r.w, r.h );
		}

		function render() {
			if ( ! state.ready ) {
				return;
			}

			const cropping = 'crop' === state.mode;
			const r        = geometry.rotatedSize( state.ow, state.oh, state.rotate );
			const region   = cropping || ! state.crop ? { x: 0, y: 0, w: 1, h: 1 } : state.crop;
			const regionW  = region.w * r.w;
			const regionH  = region.h * r.h;

			// Fit the region into the stage.
			const pad    = 12;
			const availW = Math.max( 40, el.stage.clientWidth - pad * 2 );
			const availH = Math.max( 40, el.stage.clientHeight - pad * 2 );
			const scale  = Math.min( availW / regionW, availH / regionH );
			const cssW   = Math.max( 1, Math.round( regionW * scale ) );
			const cssH   = Math.max( 1, Math.round( regionH * scale ) );
			const dpr    = Math.min( 2, root.devicePixelRatio || 1 );

			view = {
				left:   Math.round( ( el.stage.clientWidth - cssW ) / 2 ),
				top:    Math.round( ( el.stage.clientHeight - cssH ) / 2 ),
				width:  cssW,
				height: cssH,
			};

			const c = el.canvas;
			c.style.left   = view.left + 'px';
			c.style.top    = view.top + 'px';
			c.style.width  = cssW + 'px';
			c.style.height = cssH + 'px';
			c.width        = Math.round( cssW * dpr );
			c.height       = Math.round( cssH * dpr );

			const ctx = c.getContext( '2d' );
			ctx.setTransform( dpr, 0, 0, dpr, 0, 0 );
			ctx.imageSmoothingQuality = 'high';
			ctx.clearRect( 0, 0, cssW, cssH );

			// Draw the whole rotated image, shifted so the region fills the canvas.
			const fullW = r.w * scale;
			const fullH = r.h * scale;
			ctx.save();
			ctx.translate( -region.x * fullW + fullW / 2, -region.y * fullH + fullH / 2 );
			ctx.rotate( ( state.rotate * Math.PI ) / 180 );
			ctx.drawImage( state.source, ( -state.ow * scale ) / 2, ( -state.oh * scale ) / 2, state.ow * scale, state.oh * scale );
			ctx.restore();

			el.viewTools.hidden = cropping;
			el.cropTools.hidden = ! cropping;
			el.cropBox.hidden   = ! cropping;
			el.reset.hidden     = 0 === state.rotate && ! state.crop;

			if ( cropping ) {
				placeCropBox();
			}
			showDims();
		}

		function placeCropBox() {
			const d = state.draft;
			el.cropBox.style.left   = view.left + d.x * view.width + 'px';
			el.cropBox.style.top    = view.top + d.y * view.height + 'px';
			el.cropBox.style.width  = d.w * view.width + 'px';
			el.cropBox.style.height = d.h * view.height + 'px';
		}

		function showDims() {
			const crop = 'crop' === state.mode ? geometry.normalize( state.draft ) : state.crop;
			const size = geometry.resultSize( state.ow, state.oh, state.rotate, crop );
			const shape = geometry.shape( size.w, size.h );
			let text = `${ size.w } × ${ size.h } px · ${ shape.charAt( 0 ).toUpperCase() + shape.slice( 1 ) }`;
			if ( size.w !== state.ow || size.h !== state.oh ) {
				text += ` (original ${ state.ow } × ${ state.oh })`;
			}
			el.dims.textContent = text;
		}

		// ---- Controller ---------------------------------------------------

		function controller() {
			return {
				/** The user rotated or cropped something not yet saved. */
				hasChanges() {
					return state.ready && ( state.rotate !== saved.rotate || ! geometry.sameCrop( state.crop, saved.crop ) );
				},
				/** Saving should send an edit (changes, or sideways legacy thumbs). */
				needsSave() {
					return this.hasChanges() || state.legacy;
				},
				isCropping() {
					return 'crop' === state.mode;
				},
				/** Body for POST …/edit. */
				payload() {
					if ( 0 === state.rotate && ! state.crop && img.edit ) {
						return { action: 'restore' };
					}
					return { action: 'apply', rotate: state.rotate, crop: state.crop };
				},
				destroy() {
					ac.abort();
					drag = null;
					if ( source ) {
						source.src = '';
					}
				},
			};
		}

		return controller();
	}

	root.BltGalleryImageEditor = { geometry, create };
} )( typeof window !== 'undefined' ? window : globalThis );
