/** @jsxRuntime classic */
/** @jsx createElement */
/** @jsxFrag Fragment */
import { registerPlugin } from '@wordpress/plugins';
import * as wpEditor from '@wordpress/editor';
import * as wpEditPost from '@wordpress/edit-post';
import {
	Button,
	Modal,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useSelect, useDispatch } from '@wordpress/data';
import {
	createElement,
	Fragment,
	useState,
	useEffect,
	useCallback,
	useRef,
} from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf, _n } from '@wordpress/i18n';

const PluginDocumentSettingPanel =
	wpEditor.PluginDocumentSettingPanel || wpEditPost.PluginDocumentSettingPanel;

function copyToClipboard( text ) {
	if ( navigator.clipboard && navigator.clipboard.writeText ) {
		return navigator.clipboard.writeText( text );
	}
	return new Promise( ( resolve, reject ) => {
		const area = document.createElement( 'textarea' );
		area.value = text;
		area.style.position = 'fixed';
		area.style.opacity = '0';
		document.body.appendChild( area );
		area.select();
		try {
			document.execCommand( 'copy' );
			resolve();
		} catch ( err ) {
			reject( err );
		} finally {
			document.body.removeChild( area );
		}
	} );
}

function triggerFileDownload( dataUri, filename ) {
	const anchor = document.createElement( 'a' );
	anchor.href = dataUri;
	anchor.download = filename;
	document.body.appendChild( anchor );
	anchor.click();
	document.body.removeChild( anchor );
}

function LupofySidebarPanel() {
	const boot = window.lupofyEditor || {};

	const { postId, postStatus, isSaving, metaCustomAlias } = useSelect(
		( select ) => {
			const editor = select( 'core/editor' );
			const meta = editor.getEditedPostAttribute( 'meta' ) || {};
			return {
				postId: editor.getCurrentPostId(),
				postStatus: editor.getEditedPostAttribute( 'status' ),
				isSaving: editor.isSavingPost(),
				metaCustomAlias: meta._lupofy_custom_alias || '',
			};
		},
		[]
	);

	const { editPost } = useDispatch( 'core/editor' );

	const [ loading, setLoading ] = useState( true );
	const [ connected, setConnected ] = useState( Boolean( boot.connected ) );
	const [ autoCreate, setAutoCreate ] = useState( Boolean( boot.autoCreate ) );
	const [ settingsUrl, setSettingsUrl ] = useState( boot.settingsUrl || '' );
	const [ link, setLink ] = useState( null );
	const [ errorState, setErrorState ] = useState( null );

	const [ copied, setCopied ] = useState( false );
	const [ creating, setCreating ] = useState( false );
	const [ refreshingStats, setRefreshingStats ] = useState( false );
	const [ manualAlias, setManualAlias ] = useState( '' );
	const [ suggestedAlias, setSuggestedAlias ] = useState( '' );
	const aliasPrefilledRef = useRef( false );

	const [ editingAlias, setEditingAlias ] = useState( false );
	const [ aliasDraft, setAliasDraft ] = useState( '' );
	const [ savingAlias, setSavingAlias ] = useState( false );

	const [ qrOpen, setQrOpen ] = useState( false );
	const [ qrLoading, setQrLoading ] = useState( false );
	const [ qrData, setQrData ] = useState( null );
	const [ qrError, setQrError ] = useState( '' );
	const [ downloadingPng, setDownloadingPng ] = useState( false );

	const prevStatusRef = useRef( postStatus );
	const prevSavingRef = useRef( isSaving );

	const fetchPostLink = useCallback(
		( forceRefresh = false ) => {
			if ( ! postId ) {
				return Promise.resolve();
			}
			const query = forceRefresh ? '?refresh=1' : '';
			return apiFetch( {
				path: `/lupofy/v1/post/${ postId }/link${ query }`,
			} )
				.then( ( res ) => {
					setConnected( Boolean( res.connected ) );
					setAutoCreate( Boolean( res.auto_create ) );
					if ( res.settings_url ) {
						setSettingsUrl( res.settings_url );
					}
					setLink( res.link || null );
					setErrorState( res.error || null );
					if ( res.link && res.link.alias ) {
						setAliasDraft( res.link.alias );
					}
					const nextSuggested = res.suggested_alias || '';
					setSuggestedAlias( nextSuggested );
					if ( ! res.link && ! aliasPrefilledRef.current ) {
						setManualAlias(
							res.custom_alias || nextSuggested || ''
						);
						aliasPrefilledRef.current = true;
					}
				} )
				.catch( ( err ) => {
					setErrorState( {
						code: err.code || 'server_error',
						message:
							err.message ||
							__( "Couldn't reach Lupofy, try again.", 'lupofy' ),
						upgrade_url: err.data?.upgrade_url || '',
					} );
				} )
				.finally( () => {
					setLoading( false );
					setRefreshingStats( false );
				} );
		},
		[ postId ]
	);

	useEffect( () => {
		fetchPostLink();
	}, [ fetchPostLink ] );

	// Refresh shortly after a post transitions to published so the background cron link appears.
	useEffect( () => {
		const finishedSaving = prevSavingRef.current && ! isSaving;
		const justPublished =
			postStatus === 'publish' &&
			( prevStatusRef.current !== 'publish' || finishedSaving ) &&
			! link &&
			autoCreate &&
			connected;

		prevStatusRef.current = postStatus;
		prevSavingRef.current = isSaving;

		if ( justPublished ) {
			const timer = window.setTimeout( () => {
				fetchPostLink();
			}, 2500 );
			return () => window.clearTimeout( timer );
		}
		return undefined;
	}, [ postStatus, isSaving, link, autoCreate, connected, fetchPostLink ] );

	const handleCopy = () => {
		if ( ! link?.short_url ) {
			return;
		}
		copyToClipboard( link.short_url ).then( () => {
			setCopied( true );
			window.setTimeout( () => setCopied( false ), 1800 );
		} );
	};

	const handleRefreshStats = () => {
		setRefreshingStats( true );
		fetchPostLink( true );
	};

	const formatUpdatedAgo = ( timestamp ) => {
		const ts = Number( timestamp || 0 );
		if ( ! ts ) {
			return __( 'Updated just now', 'lupofy' );
		}
		const diffMin = Math.floor(
			Math.max( 0, Date.now() / 1000 - ts ) / 60
		);
		if ( diffMin < 1 ) {
			return __( 'Updated just now', 'lupofy' );
		}
		return sprintf(
			/* translators: %d: number of minutes since click stats were fetched */
			_n(
				'Updated %d min ago',
				'Updated %d mins ago',
				diffMin,
				'lupofy'
			),
			diffMin
		);
	};

	const handleCreate = () => {
		setCreating( true );
		setErrorState( null );

		const trimmed = manualAlias.trim();
		const autoFallback = trimmed === '' || trimmed === suggestedAlias;

		apiFetch( {
			path: `/lupofy/v1/post/${ postId }/link`,
			method: 'POST',
			data: { alias: trimmed, auto_fallback: autoFallback },
		} )
			.then( ( res ) => {
				setLink( res.link || null );
				setErrorState( res.error || null );
				if ( res.link?.alias ) {
					setAliasDraft( res.link.alias );
				}
			} )
			.catch( ( err ) => {
				setErrorState( {
					code: err.code || 'api_error',
					message:
						err.message ||
						__( "Couldn't reach Lupofy, try again.", 'lupofy' ),
					upgrade_url: err.data?.upgrade_url || '',
				} );
			} )
			.finally( () => {
				setCreating( false );
			} );
	};

	const handleSaveAlias = () => {
		const trimmed = aliasDraft.trim();
		if ( ! trimmed ) {
			return;
		}

		setSavingAlias( true );
		setErrorState( null );

		apiFetch( {
			path: `/lupofy/v1/post/${ postId }/link`,
			method: 'PATCH',
			data: { alias: trimmed },
		} )
			.then( ( res ) => {
				setLink( res.link || null );
				setEditingAlias( false );
				setErrorState( null );
			} )
			.catch( ( err ) => {
				setErrorState( {
					code: err.code || 'api_error',
					message:
						err.message ||
						__( "Couldn't reach Lupofy, try again.", 'lupofy' ),
					upgrade_url: err.data?.upgrade_url || '',
				} );
			} )
			.finally( () => {
				setSavingAlias( false );
			} );
	};

	const handleOpenQr = () => {
		setQrOpen( true );
		setQrLoading( true );
		setQrError( '' );
		setQrData( null );

		apiFetch( {
			path: `/lupofy/v1/post/${ postId }/qr?format=svg&size=300`,
		} )
			.then( ( res ) => {
				setQrData( res );
			} )
			.catch( ( err ) => {
				setQrError(
					err.message ||
						__( "Couldn't reach Lupofy, try again.", 'lupofy' )
				);
			} )
			.finally( () => {
				setQrLoading( false );
			} );
	};

	const handleDownloadSvg = () => {
		if ( qrData?.data_uri ) {
			triggerFileDownload(
				qrData.data_uri,
				qrData.filename || 'lupofy-qr.svg'
			);
		}
	};

	const handleDownloadPng = () => {
		setDownloadingPng( true );
		apiFetch( {
			path: `/lupofy/v1/post/${ postId }/qr?format=png&size=600`,
		} )
			.then( ( res ) => {
				if ( res?.data_uri ) {
					triggerFileDownload(
						res.data_uri,
						res.filename || 'lupofy-qr.png'
					);
				}
			} )
			.catch( ( err ) => {
				setQrError(
					err.message ||
						__( "Couldn't reach Lupofy, try again.", 'lupofy' )
				);
			} )
			.finally( () => {
				setDownloadingPng( false );
			} );
	};

	if ( ! PluginDocumentSettingPanel ) {
		return null;
	}

	const renderError = () => {
		if ( ! errorState || ! errorState.message ) {
			return null;
		}
		return (
			<div className="lupofy-editor-notice lupofy-editor-notice--error">
				<span>{ errorState.message }</span>
				{ errorState.upgrade_url ? (
					<div>
						<a
							href={ errorState.upgrade_url }
							target="_blank"
							rel="noopener noreferrer"
						>
							{ `${ __( 'Upgrade plan', 'lupofy' ) } \u2192` }
						</a>
					</div>
				) : null }
				{ errorState.code === 'unauthorized' && settingsUrl ? (
					<div>
						<a href={ settingsUrl }>
							{ `${ __( 'Reconnect', 'lupofy' ) } \u2192` }
						</a>
					</div>
				) : null }
				{ errorState.code === 'domain_not_allowed' && settingsUrl ? (
					<div>
						<a href={ settingsUrl }>
							{ `${ __( 'Choose another domain', 'lupofy' ) } \u2192` }
						</a>
					</div>
				) : null }
			</div>
		);
	};

	return (
		<PluginDocumentSettingPanel
			name="lupofy-short-link"
			title={ __( 'Lupofy Short Link', 'lupofy' ) }
			className="lupofy-editor-panel"
		>
			<div className="lupofy-editor-box">
				{ loading ? (
					<div style={ { textAlign: 'center', padding: '12px 0' } }>
						<Spinner />
					</div>
				) : ! connected ? (
					<div className="lupofy-editor-notice lupofy-editor-notice--info">
						<p style={ { margin: '0 0 8px' } }>
							{ __(
								'Connect your Lupofy account to create branded short links and track clicks.',
								'lupofy'
							) }
						</p>
						<Button
							variant="primary"
							size="compact"
							href={ settingsUrl }
						>
							{ __( 'Connect to Lupofy', 'lupofy' ) }
						</Button>
					</div>
				) : (
					<>
						{ renderError() }

						{ link ? (
							<>
								<div className="lupofy-editor-url-card">
									<a
										href={ link.short_url }
										target="_blank"
										rel="noopener noreferrer"
										title={ link.short_url }
									>
										{ link.short_url.replace(
											/^https?:\/\//,
											''
										) }
									</a>
									<Button
										variant="secondary"
										size="small"
										onClick={ handleCopy }
									>
										{ copied
											? __( 'Copied!', 'lupofy' )
											: __( 'Copy', 'lupofy' ) }
									</Button>
								</div>

								<div className="lupofy-editor-stats">
									<div className="lupofy-stat-box">
										<span className="lupofy-stat-box__num">
											{ Number(
												link.clicks_7d || 0
											).toLocaleString() }
										</span>
										<span className="lupofy-stat-box__label">
											{ __( 'Last 7 days', 'lupofy' ) }
										</span>
									</div>
									<div className="lupofy-stat-box">
										<span className="lupofy-stat-box__num">
											{ Number(
												link.clicks_total || 0
											).toLocaleString() }
										</span>
										<span className="lupofy-stat-box__label">
											{ __( 'Total clicks', 'lupofy' ) }
										</span>
									</div>
								</div>

								<div className="lupofy-stats-freshness">
									<span>
										{ formatUpdatedAgo(
											link.stats_updated_at
										) }
									</span>
									<Button
										variant="link"
										size="small"
										disabled={ refreshingStats }
										onClick={ handleRefreshStats }
									>
										{ refreshingStats
											? __( 'Refreshing...', 'lupofy' )
											: __( 'Refresh', 'lupofy' ) }
									</Button>
								</div>

								<div className="lupofy-editor-actions">
									<Button
										variant="secondary"
										size="small"
										onClick={ () => {
											setAliasDraft( link.alias || '' );
											setEditingAlias( ! editingAlias );
										} }
									>
										{ __( 'Edit alias', 'lupofy' ) }
									</Button>
									<Button
										variant="secondary"
										size="small"
										onClick={ handleOpenQr }
									>
										{ __( 'QR code', 'lupofy' ) }
									</Button>
									{ link.dashboard_url ? (
										<Button
											variant="link"
											size="small"
											href={ link.dashboard_url }
											target="_blank"
											rel="noopener noreferrer"
										>
											{ `${ __(
												'Open in Lupofy',
												'lupofy'
											) } ↗` }
										</Button>
									) : null }
								</div>

								{ editingAlias ? (
									<div className="lupofy-editor-alias-form">
										<TextControl
											label={ __(
												'Custom alias',
												'lupofy'
											) }
											value={ aliasDraft }
											onChange={ setAliasDraft }
											__nextHasNoMarginBottom
										/>
										<div className="lupofy-editor-actions">
											<Button
												variant="primary"
												size="small"
												isBusy={ savingAlias }
												disabled={ savingAlias }
												onClick={ handleSaveAlias }
											>
												{ __( 'Save', 'lupofy' ) }
											</Button>
											<Button
												variant="tertiary"
												size="small"
												onClick={ () =>
													setEditingAlias( false )
												}
											>
												{ __( 'Cancel', 'lupofy' ) }
											</Button>
										</div>
									</div>
								) : null }
							</>
						) : postStatus !== 'publish' ? (
							<>
								<div className="lupofy-editor-notice lupofy-editor-notice--info">
									{ autoCreate
										? __(
												'A short link will be created when you publish.',
												'lupofy'
										  )
										: __(
												'Auto-create is off. You can create a short link after publishing.',
												'lupofy'
										  ) }
								</div>
								<TextControl
									label={ __(
										'Custom alias (optional)',
										'lupofy'
									) }
									value={ metaCustomAlias }
									placeholder={ __(
										'e.g. spring-guide',
										'lupofy'
									) }
									onChange={ ( val ) =>
										editPost( {
											meta: {
												_lupofy_custom_alias: val,
											},
										} )
									}
									__nextHasNoMarginBottom
								/>
							</>
						) : (
							<>
								<p style={ { margin: 0, color: '#64748b' } }>
									{ __(
										'This published post does not have a Lupofy short link yet.',
										'lupofy'
									) }
								</p>
								<TextControl
									label={ __(
										'Custom alias (optional)',
										'lupofy'
									) }
									value={ manualAlias }
									placeholder={ __(
										'Leave blank to use default',
										'lupofy'
									) }
									onChange={ setManualAlias }
									__nextHasNoMarginBottom
								/>
								<Button
									variant="primary"
									isBusy={ creating }
									disabled={ creating }
									onClick={ handleCreate }
								>
									{ __( 'Create short link', 'lupofy' ) }
								</Button>
							</>
						) }
					</>
				) }
			</div>

			{ qrOpen ? (
				<Modal
					title={ __( 'Short Link QR Code', 'lupofy' ) }
					onRequestClose={ () => setQrOpen( false ) }
				>
					<div className="lupofy-modal__qr-preview">
						{ qrLoading ? (
							<div className="lupofy-spinner-wrap">
								<Spinner />
								<span>
									{ __( 'Generating QR code...', 'lupofy' ) }
								</span>
							</div>
						) : qrError ? (
							<div className="lupofy-editor-notice lupofy-editor-notice--error">
								{ qrError }
							</div>
						) : qrData?.data_uri ? (
							<img
								src={ qrData.data_uri }
								alt={ __( 'Short link QR code', 'lupofy' ) }
							/>
						) : null }
					</div>
					<div className="lupofy-modal__actions">
						<Button
							variant="primary"
							isBusy={ downloadingPng }
							disabled={ qrLoading || Boolean( qrError ) || downloadingPng }
							onClick={ handleDownloadPng }
						>
							{ __( 'Download PNG', 'lupofy' ) }
						</Button>
						<Button
							variant="secondary"
							disabled={ qrLoading || Boolean( qrError ) || ! qrData }
							onClick={ handleDownloadSvg }
						>
							{ __( 'Download SVG', 'lupofy' ) }
						</Button>
					</div>
				</Modal>
			) : null }
		</PluginDocumentSettingPanel>
	);
}

registerPlugin( 'lupofy-short-link-panel', {
	render: LupofySidebarPanel,
} );
