<?php

/*
 * To change this template, choose Tools | Templates
 * and open the template in the editor.
 */

/**
 * Description of class GenerationFacturePDF
 * @author mathurin
 */
class GenerationFacturePDF extends GenerationPDF {

    const BATCH_SAVE = 15;

    function __construct(Generation $g, $config = null, $options = null) {
        parent::__construct($g, $config, $options);
    }

    public function preGeneratePDF() {
        parent::preGeneratePDF();
        $arguments = $this->generation->arguments->toArray();

        $regions = null;
        $interpro = null;
        if(sfConfig::get('app_facturation_region')) {
            $regions[] = sfConfig::get('app_facturation_region');
        }
        if (isset($arguments['region'])) {
            $regions = [$arguments['region']];
        }
        if (isset($arguments['interpro'])) {
            $interpro = $arguments['interpro'];
        }

        if (!isset($arguments['cleanonly']) || !$arguments['cleanonly']) {

        $allMouvementsByRegion = FactureClient::getInstance()->getMouvementsForMasse($interpro, $regions);

        $mouvementsBySoc = FactureClient::getInstance()->getMouvementsNonFacturesBySoc($allMouvementsByRegion);
        if (!isset($arguments['modele']) || !$arguments['modele']) {
            throw new sfException("Le modele n'existe pas dans les arguments de la génération");
        }
        $mouvementsBySoc = FactureClient::getInstance()->filterWithParameters($mouvementsBySoc, $arguments);
        $message_communication = (array_key_exists('message_communication', $arguments)) ? $arguments['message_communication'] : null;
        if (!$this->generation->exist('somme'))
          $this->generation->somme = 0;
        $cpt = count($this->generation->documents);
        foreach ($mouvementsBySoc as $societeID => $mouvementsSoc) {
          $societe = SocieteClient::getInstance()->find($societeID);
          if (!$societe)
              throw new sfException($societeID . " unknown :(");
          $modele = $arguments['modele'];
          $facture = FactureClient::getInstance()->createDocFromMouvements($mouvementsSoc, $societe, $modele, $arguments['date_facturation'], $message_communication, $interpro);
          if (!$facture) {
              continue;
          }
          $facture->save();
          $this->generation->somme += $facture->total_ht;
          $this->generation->documents->add($cpt, $facture->_id);
          $cpt++;
        }

        }

        $this->cleanMouvementNonFacturables($interpro, $regions, $arguments);

    }

    public function cleanMouvementNonFacturables($interpro, $regions, $arguments) {
        $allMouvementsByRegion = FactureClient::getInstance()->getMouvementsForMasse($interpro, $regions, true);
        $mouvementsBySoc = FactureClient::getInstance()->getMouvementsNonFacturesBySoc($allMouvementsByRegion);
        $mouvementsBySoc = FactureClient::getInstance()->filterWithParameters($mouvementsBySoc, $arguments, false);
        foreach ($mouvementsBySoc as $societeID => $mouvementsSoc) {
            $somme = 0;
            foreach ($mouvementsSoc as $key => $ligneByType) {
                $somme += $ligneByType->prix_unitaire * $ligneByType->quantite;
            }
            //Si la somme des mouvements ne s'annule pas, on ne nettoye pas les mouvements
            if ($somme) {
                continue;
            }
            $real_mvts = [];
            foreach ($mouvementsSoc as $mvtkey => $ligneByType) {
                $doc_to_save = [];
                foreach ($ligneByType->origines as $o) {
                    $doc_mvt = explode(':', $o);
                    $real_mvt = FactureClient::getInstance()->retrieveMouvement($ligneByType->etablissement_identifiant, $doc_mvt[0], $doc_mvt[1]);
                    $real_mvt->facturer(-1);
                    $doc = $real_mvt->getDocument();
                    $doc_to_save[$doc->_id] = $doc;
                }
                foreach($doc_to_save as $id => $doc) {
                    $doc->save();
                }
            }
        }
    }

    protected function generatePDFForADocumentId($factureid) {
      $facture = FactureClient::getInstance()->find($factureid);
      if (!$facture) {
	throw new sfException("Facture $factureid doesn't exist\n");
      }
      return new FactureLatex($facture, $this->config);
    }

    protected function getDocumentName() {
      return "Factures";
    }

    function postGeneratePDF() {
        $arguments = $this->generation->arguments->toArray();
        $interpro = null;
        if (isset($arguments['interpro'])) {
            $interpro = $arguments['interpro'];
        }

        if (!FactureConfiguration::getInstance($interpro)->hasPostGenerationBL()) {
            return false;
        }

        if(!file_exists(sfConfig::get('sf_root_dir')."/".FactureConfiguration::getInstance($interpro)->getPostGenerationBLScript())) {
            throw new Exception("Script doesn't exist");
        }
        exec("cd ".sfConfig::get('sf_root_dir')." && bash ".FactureConfiguration::getInstance($interpro)->getPostGenerationBLScript(). " $interpro", $generatedFiles);
        foreach($generatedFiles as $file) {
            $names = explode('|', $file);
            $this->generation->add('fichiers')->add($this->publishFile($names[0], $this->generation->date_emission.'-'.$names[1], ''), $names[2]);
        }
        return true;
    }

}
