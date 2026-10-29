<?php

use MediaWiki\Api\ApiMain;
use MediaWiki\Api\ApiQuery;
use MediaWiki\Api\ApiQueryRevisions;
use MediaWiki\Api\Hook\APIAfterExecuteHook;
use MediaWiki\Api\Hook\APIGetAllowedParamsHook;
use MediaWiki\Api\Hook\APIQueryAfterExecuteHook;
use MediaWiki\Block\HideUserUtils;
use MediaWiki\Logging\LogEventsList;
use MediaWiki\Logging\LogPage;
use MediaWiki\Revision\RevisionRecord;
use Wikimedia\ParamValidator\ParamValidator;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\SelectQueryBuilder;

class FlaggedRevsApiHooks implements
	APIAfterExecuteHook,
	APIGetAllowedParamsHook,
	APIQueryAfterExecuteHook
{

	/** @var WeakMap<ApiMain, true> Requests that reveal a hidden reviewer name */
	private WeakMap $revealedHiddenReviewer;

	public function __construct(
		private readonly IConnectionProvider $dbProvider,
		private readonly HideUserUtils $hideUserUtils
	) {
		$this->revealedHiddenReviewer = new WeakMap();
	}

	/**
	 * Add rvprop=flagged to action=query&prop=revisions. Only shows up in the results if the page
	 * has a stable revision.
	 *
	 * @inheritDoc
	 */
	public function onAPIGetAllowedParams( $module, &$params, $flags ) {
		if ( !$module instanceof ApiQueryRevisions ) {
			return;
		}
		$params['prop'][ParamValidator::PARAM_TYPE][] = 'flagged';
	}

	/**
	 * Add rvprop=flagged to action=query&prop=revisions. Only shows up in the results if the page
	 * has a stable revision.
	 *
	 * @inheritDoc
	 */
	public function onAPIQueryAfterExecute( $module ) {
		if ( !$module instanceof ApiQueryRevisions ) {
			return;
		}
		$params = $module->extractRequestParams( false );
		if ( !in_array( 'flagged', $params['prop'] ?? [] ) ) {
			return;
		}
		if ( !in_array( 'ids', $params['prop'] ) ) {
			$module->dieWithError(
				[ 'apierror-invalidparammix-mustusewith', 'rvprop=flagged', 'rvprop=ids' ], 'missingparam'
			);
		}
		// Get all requested pageids/revids in a mapping:
		// pageid => revid => array_index of the revision
		// we will need this later to add data to the result array
		$result = $module->getResult();
		$data = (array)$result->getResultData( [ 'query', 'pages' ], [ 'Strip' => 'all' ] );
		$pageids = [];
		foreach ( $data as $pageid => $page ) {
			if ( is_array( $page ) && array_key_exists( 'revisions', $page ) ) {
				foreach ( $page['revisions'] as $index => $rev ) {
					if ( is_array( $rev ) && array_key_exists( 'revid', $rev ) ) {
						$pageids[$pageid][$rev['revid']] = $index;
					}
				}
			}
		}
		if ( $pageids === [] ) {
			return;
		}

		// Construct SQL Query
		$db = $this->dbProvider->getReplicaDatabase();

		$qb = $db->newSelectQueryBuilder()
			->select( [
				'fr_page_id',
				'fr_rev_id',
				'fr_timestamp',
				'fr_tags',
				'fr_user',
				'user_name',
				'rev_deleted',
				'rev_author' => 'author.actor_user'
			] )
			->from( 'flaggedrevs' )
			->join( 'user', null, 'fr_user=user_id' )
			->join( 'revision', null, 'rev_id=fr_rev_id' )
			->join( 'actor', 'author', 'author.actor_id=rev_actor' );
		$this->hideUserUtils->addFieldToBuilder( $qb, 'fr_user' );
		$this->addReviewLogFields( $qb, $db );

		$where = [];
		// Construct WHERE-clause to avoid multiplying the number of scanned rows
		// as flaggedrevs table has composite primary key (fr_page_id,fr_rev_id)
		foreach ( $pageids as $pageid => $revids ) {
			$where[] = $db->andExpr( [
				'fr_page_id' => $pageid,
				'fr_rev_id' => array_keys( $revids ),
			] );
		}
		$qb->where( $db->orExpr( $where ) );

		$res = $qb->caller( __METHOD__ )->fetchResultSet();

		$authority = $module->getAuthority();
		$canSeeHiddenUsers = $authority->isAllowed( 'hideuser' );

		// Add flagging data to result array
		foreach ( $res as $row ) {
			$index = $pageids[$row->fr_page_id][$row->fr_rev_id];
			$tags = FlaggedRevision::expandRevisionTags( $row->fr_tags );
			$data = [
				'user' 			=> $row->user_name,
				'timestamp' 	=> wfTimestamp( TS_ISO_8601, $row->fr_timestamp ),
				'level' 		=> 0,
				'level_text' 	=> 'stable',
				'tags' => array_merge( FlaggedRevision::getDefaultTags(), $tags ),
			];
			// The flaggedrevs table has no suppression field, so also honour
			// the hideuser block and the review log entries (T433020).
			$canSee = true;
			if ( $row->hu_deleted ) {
				$canSee = $canSeeHiddenUsers;
				if ( $canSee ) {
					$data['userhidden'] = true;
				}
			}
			if ( $row->fr_log_user_deleted ) {
				$logBits = LogPage::DELETED_USER;
				if ( $row->fr_log_user_suppressed ) {
					$logBits |= LogPage::DELETED_RESTRICTED;
					$data['suppressed'] = true;
				}
				$data['userhidden'] = true;
				$canSee = $canSee && LogEventsList::userCanBitfield( $logBits, LogPage::DELETED_USER, $authority );
			}
			// Autoreviews are not logged, so also honour the revision's own user
			// field when its author is the reviewer
			$revDeleted = (int)$row->rev_deleted;
			if ( (int)$row->rev_author === (int)$row->fr_user && ( $revDeleted & RevisionRecord::DELETED_USER ) ) {
				if ( $revDeleted & RevisionRecord::DELETED_RESTRICTED ) {
					$data['suppressed'] = true;
				}
				$data['userhidden'] = true;
				$canSee = $canSee &&
					RevisionRecord::userCanBitfield( $revDeleted, RevisionRecord::DELETED_USER, $authority );
			}
			if ( !$canSee ) {
				unset( $data['user'] );
			} elseif ( isset( $data['userhidden'] ) ) {
				$this->revealedHiddenReviewer[$module->getMain()] = true;
			}
			$result->addValue(
				[ 'query', 'pages', $row->fr_page_id, 'revisions', $index ],
				'flagged',
				$data
			);
		}
	}

	/**
	 * Revealing a hidden reviewer name depends on the requester's rights, but the
	 * revisions module only varies the cache mode for revision deletion rights.
	 *
	 * @inheritDoc
	 */
	public function onAPIAfterExecute( $module ) {
		if ( $module instanceof ApiQuery && isset( $this->revealedHiddenReviewer[$module->getMain()] ) ) {
			$module->getMain()->setCacheMode( 'private' );
		}
	}

	/**
	 * Add fields telling if a review log entry by the reviewer has the user field suppressed.
	 * Only the entries of the recorded reviewer count: other people can review the same
	 * revision too. The rev_id is cast so the log_search index stays usable.
	 */
	private function addReviewLogFields( SelectQueryBuilder $qb, IReadableDatabase $db ): void {
		$logging = $db->tableName( 'logging' );
		$logSearch = $db->tableName( 'log_search' );
		$actor = $db->tableName( 'actor' );
		$revId = $db->buildStringCast( 'fr_rev_id' );
		$user = LogPage::DELETED_USER;
		$both = LogPage::DELETED_USER | LogPage::DELETED_RESTRICTED;
		$exists = static fn ( string $cond ): string =>
			"EXISTS (SELECT 1 FROM $logging JOIN $logSearch ON ls_log_id = log_id " .
			"JOIN $actor ON actor_id = log_actor " .
			"WHERE log_type = 'review' AND ls_field = 'rev_id' AND ls_value = $revId " .
			"AND actor_user = fr_user AND $cond)";
		$qb->field(
			$exists( $db->bitAnd( 'log_deleted', $user ) . ' != 0' ),
			'fr_log_user_deleted'
		);
		$qb->field(
			$exists( $db->bitAnd( 'log_deleted', $both ) . " = $both" ),
			'fr_log_user_suppressed'
		);
	}
}
