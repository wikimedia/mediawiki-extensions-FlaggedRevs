<?php

namespace MediaWiki\Extension\FlaggedRevs\Backend;

use MediaWiki\Specials\Hook\ContribsPager__getQueryInfoHook;
use MediaWiki\Specials\Hook\SpecialContributions__getForm__filtersHook;
use Wikimedia\Rdbms\RawSQLExpression;

class FlaggedRevsContributionsHooks implements
	SpecialContributions__getForm__filtersHook,
	ContribsPager__getQueryInfoHook
{

	/**
	 * @inheritDoc
	 */
	public function onSpecialContributions__getForm__filters( $sp, &$filters ) {
		$filters[] = [
			'type' => 'check',
			'label-message' => 'flaggedrevs-contributions-filters-unreviewed-only',
			'name' => 'flaggedrevs-only-pending',
		];
	}

	/**
	 * @inheritDoc
	 */
	public function onContribsPager__getQueryInfo( $pager, &$queryInfo ) {
		if ( $pager->getConfig()->get( 'FlaggedRevsProtection' ) ) {
			return;
		}

		// Highlight reviewed revisions, see FlaggedRevsUIHooks::onContributionsLineEnding()
		$queryInfo['tables'][] = 'flaggedrevs';
		$queryInfo['fields'][] = 'fr_rev_id';
		$queryInfo['join_conds']['flaggedrevs'] = [ 'LEFT JOIN', "fr_rev_id = rev_id" ];
		// Highlight unchecked content
		$queryInfo['tables'][] = 'flaggedpages';
		$queryInfo['fields'][] = 'fp_stable';
		$queryInfo['fields'][] = 'fp_pending_since';
		$queryInfo['join_conds']['flaggedpages'] = [ 'LEFT JOIN', "fp_page_id = rev_page" ];

		if ( $pager->getContext()->getRequest()->getBool( 'flaggedrevs-only-pending' ) ) {
			$dbr = $pager->getDatabase();
			// filter down to pending changes only
			$queryInfo['conds'][] = $dbr->orExpr( [
				$dbr->expr( 'fp_pending_since', '!=', null )->andExpr( new RawSQLExpression( 'fp_stable < rev_id' ) ),
				'fp_stable' => null,
			] );
		}
	}
}
