<?php

namespace App\Livewire\Traits;

/**
 * 台帳リストの検索条件から、件数を数え直すかを決める署名を作る。
 *
 * 旧一覧の RecordsTable と新一覧の V2\IndexManager が共有する（#514）。
 * 署名が前回と同じなら件数は変わらないとみなし、数え直しを省く。
 * 並び順と 1 ページの件数は件数を変えないので含めない。
 * 使う側は search、searchContext、filterStatus、useSemanticSearch、useSynonym、useTechnicalTerm、
 * useScopePartialMatch、selectedLedgerDefineIds、selectedFolderIds を持つ。
 */
trait BuildsLedgerListSignature
{
    /**
     * 署名へ足す条件。旧一覧は足さない（署名を変えない）。新一覧が期間を足す。
     *
     * @return array<string, mixed>
     */
    protected function extraTotalRecordsSignaturePayload(): array
    {
        return [];
    }

    /**
     * @param  array<int, int>  $searchTargetLedgerDefineIds  検索の対象になる台帳定義 ID
     */
    protected function buildTotalRecordsQuerySignature(array $searchTargetLedgerDefineIds): string
    {
        $payload = [
            'search' => $this->search,
            'search_target_ledger_define_ids' => array_values(array_map(
                'intval',
                array_unique($searchTargetLedgerDefineIds)
            )),
            'keywords' => $this->searchContext->keywords ?? [],
            'noun_terms' => $this->searchContext->nounTerms ?? [],
            'tags' => $this->searchContext->tags ?? [],
            'highlights' => $this->searchContext->highlights ?? [],
            'synonyms' => $this->searchContext->synonyms ?? [],
            'filter' => $this->searchContext->filter ?? [],
            'filter_status' => $this->filterStatus,
            'use_semantic_search' => $this->useSemanticSearch,
            'use_synonym' => $this->useSynonym,
            'use_technical_term' => $this->useTechnicalTerm,
            'use_scope_partial_match' => $this->useScopePartialMatch,
            'selected_ledger_define_ids' => array_values(array_map(
                'intval',
                $this->selectedLedgerDefineIds ?? []
            )),
            'selected_folder_ids' => array_values(array_map(
                'intval',
                $this->selectedFolderIds ?? []
            )),
        ] + $this->extraTotalRecordsSignaturePayload();

        return sha1(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
