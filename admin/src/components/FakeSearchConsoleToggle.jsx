/**
 * Fake Search Console Toggle
 *
 * Site-wide switch answering Search Console analytics queries with invented
 * data built from the published content. Shown only in dev mode.
 *
 * @package AIForgeDevTools
 */
import { useState, useEffect } from '@wordpress/element';
import { ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import api from '../api/client';

const SYNC_LABELS = {
	started: __(
		'Synchro lancée : les données arrivent dans quelques secondes.',
		'ai-forge-devtools'
	),
	running: __(
		'Une synchro est déjà en cours, elle reprendra ces données à la suivante.',
		'ai-forge-devtools'
	),
	throttled: __(
		'Synchro limitée à une toutes les 10 minutes : réessayez plus tard depuis Réglages.',
		'ai-forge-devtools'
	),
	skipped: __(
		"Aucune synchro lancée : choisissez d'abord une propriété dans Réglages, Intégrations.",
		'ai-forge-devtools'
	),
	unavailable: __(
		'Search Console indisponible pour cette licence.',
		'ai-forge-devtools'
	),
};

export default function FakeSearchConsoleToggle() {
	const [ enabled, setEnabled ] = useState( false );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ message, setMessage ] = useState( '' );

	useEffect( () => {
		api.getFakeSearchConsole()
			.then( ( response ) =>
				setEnabled( Boolean( response.data.enabled ) )
			)
			.catch( ( error ) =>
				console.error( 'Failed to load fake Search Console:', error )
			)
			.finally( () => setIsLoading( false ) );
	}, [] );

	const handleToggle = async ( next ) => {
		setIsSaving( true );
		setMessage( '' );
		try {
			const response = await api.setFakeSearchConsole( next );
			setEnabled( Boolean( response.data.enabled ) );
			setMessage( SYNC_LABELS[ response.data.sync ] ?? '' );
		} catch ( error ) {
			setMessage( error.message );
		} finally {
			setIsSaving( false );
		}
	};

	return (
		<section className="aiforge-dev-section">
			<div className="aiforge-dev-section__header">
				<span className="dashicons dashicons-chart-line" />
				<div>
					<h2>
						{ __(
							'Fausses données Search Console',
							'ai-forge-devtools'
						) }
					</h2>
					<p>
						{ __(
							"Répond aux requêtes d'analyse Search Console avec des chiffres inventés à partir des contenus publiés, pour tout le site (synchro automatique comprise). La liste des propriétés et la connexion Google restent réelles. Inclut des requêtes piégées pour vérifier le nettoyage.",
							'ai-forge-devtools'
						) }
					</p>
				</div>
			</div>
			<div className="aiforge-dev-section__body">
				<ToggleControl
					label={ __(
						'Simuler Search Console',
						'ai-forge-devtools'
					) }
					checked={ enabled }
					onChange={ handleToggle }
					disabled={ isLoading || isSaving }
					__nextHasNoMarginBottom
				/>
				{ message && (
					<p className="aiforge-dev-license-scenario__hint">
						{ message }
					</p>
				) }
			</div>
		</section>
	);
}
