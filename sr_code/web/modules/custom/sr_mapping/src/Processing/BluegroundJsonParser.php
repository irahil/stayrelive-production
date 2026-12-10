<?php
namespace Drupal\sr_mapping\Processing;

use Drupal\sr_mapping\Processing\Importer;
use Drupal\sr_mapping\Processing\Profiler;
use Drupal\taxonomy\Entity\Term;
use Drupal\paragraphs\Entity\Paragraph;


class BluegroundJsonParser {

    public static function parse($property_name, $arr_property) {
        list($private_path_to_process, $private_path_completed_process, $private_path_error_process, $private_path_delete_process)
                        = Profiler::getProfileFilePath($property_name);
        try {
            $arr_file = glob("{$private_path_to_process}*.".$arr_property['file_type']);
            if (!isset($arr_file[0])) {
                \Drupal::logger('Sr_Process')->info('No Files found for provider : ' . $property_name . ' in ' . $private_path_to_process);
                return FALSE;
            }
            $counter = 0;

            foreach ($arr_file as $file) {
                echo "\nProcessing file: " . $file;
                $str_json = file_get_contents($file);
                $decodedJson = json_decode($str_json, true);
                $result = [];

                $arr_node_load_data = array();
                $counter_diff_date = 0;
                foreach($decodedJson as $record) {

                    foreach ($arr_property['field_mapping'] as $key_node_field_name => $val_json_field_details) {
                        if (isset($val_json_field_details['level1'])) {
                            $arr_node_load_data[$key_node_field_name] = (isset($record[$val_json_field_details['level1'][0]])) ? $record[$val_json_field_details['level1'][0]] : '';
                        } else if (isset($val_json_field_details['level3'])) {
                            list($level1, $level2, $level3) = explode(":", $val_json_field_details['level3'][0]);
                            $arr_node_load_data[$key_node_field_name] = (isset($record[$level1][$level2][$level3])) ? $record[$level1][$level2][$level3] : '';
                        } else if (isset($val_json_field_details['level2'])) {
                            list($level1, $level2) = explode(":", $val_json_field_details['level2'][0]);
                            $arr_node_load_data[$key_node_field_name] =
                                $record[$level1][$level2]
                                ?? $record[$level1][0][$level2]
                                ?? '';
                        } else if (isset($val_json_field_details['serialize'])) {
                            $media_list = (isset($record[$val_json_field_details['serialize'][0]])) ? ($record[$val_json_field_details['serialize'][0]]) : '';
                            $arr_media_list = array();
                            foreach($media_list as $key_media_list => $value_media_list) {
                                $arr_media_list[$key_media_list]['type'] = "image";
                                $arr_media_list[$key_media_list]['url'] = $value_media_list['url'];

                            }
                            $arr_node_load_data[$key_node_field_name] = serialize($arr_media_list);
                        } else if (isset($val_json_field_details['taxonomy'])) {
                            $arr_terms = array();
                            $arr_node_load_data[$key_node_field_name] = array();
                            if (isset($val_json_field_details['taxonomy'][0]) && isset($record[$val_json_field_details['taxonomy'][0]])) {
                                $taxonomy_data = $record[$val_json_field_details['taxonomy'][0]];
                            } else if (isset($val_json_field_details['default'])) {
                                $taxonomy_data = $val_json_field_details['default'];
                            }
                            $arr_terms = Importer::getTaxonomyTerms($taxonomy_data, $val_json_field_details['machine_name']);

                            if (is_array($arr_terms) && count($arr_terms) > 0 ) {
                                $arr_node_load_data[$key_node_field_name] =  $arr_terms;
                            }
                        } elseif (isset($val_json_field_details['level1:taxonomy']) || isset($val_json_field_details['level2:taxonomy']) || isset($val_json_field_details['level3:taxonomy'])) {
                            $arr_vocab = array();
                            $type = array_key_first($val_json_field_details);

                            switch ($type) {
                                case 'level1:taxonomy':
                                     if (isset($val_json_field_details[$type]) && isset($record[$val_json_field_details[$type]])) {
                                        $arr_vocab = $record[$val_json_field_details[$type]];
                                     }
                                     if ($key_node_field_name == "field_amenities" && is_array($arr_vocab)) {
                                         $arr_vocab = array_map(
                                             static fn($item): string => ucwords(
                                                 strtolower(str_replace('_', ' ', is_array($item) ? ($item['name'] ?? '') : $item))
                                             ),
                                             $arr_vocab
                                         );
                                     }
                                break;
                                case 'level2:taxonomy':
                                    @list($level1, $level2) = explode(":", $val_json_field_details[$type]);

                                    if (isset($record[$level1][$level2])) {
                                        $arr_vocab[] = $record[$level1][$level2];
                                    }
                                break;
                            }

                            // Setting Default
                            if (empty($arr_vocab) && isset($val_json_field_details['default'])) {
                                $arr_vocab = $val_json_field_details['default'];
                            }

                            if (!empty($arr_vocab)) {
                                // Checking for rules
                                if (isset($val_json_field_details['rule']) && $val_json_field_details['rule'] == 'strip_number') {
                                    $arr_vocab = preg_replace("/[^a-zA-Z]+/", "", $arr_vocab);
                                    // Conver to camel case
                                    $arr_vocab = lcfirst(str_replace(' ', '', ucwords($arr_vocab)));
                                }

                                $arr_terms = Importer::getTaxonomyTerms($arr_vocab, $val_json_field_details['machine_name']);
                                if (is_array($arr_terms) && count($arr_terms) > 0 ) {
                                    $arr_node_load_data[$key_node_field_name] = $arr_terms;
                                }
                            }
                        } elseif (isset($val_json_field_details['serialize_composite_image'])) {
                            @list($level1, $level2) = explode(":", $val_json_field_details['serialize_composite_image']);
                            $arr_image = array();
                            if (isset($record[$level1][$level2])) {
                                foreach ($record[$level1][$level2] as $val_img_dlts) {
                                    $arr_image[] = array(
                                        'type' => 'image',
                                        'url' => $val_img_dlts['url']
                                    );
                                }
                             }
                             $arr_node_load_data[$key_node_field_name] = serialize($arr_image);
                        } elseif (isset($val_json_field_details['level1:paragraph'])) {
                            $arr_desc = array();
                            if (isset($record[$val_json_field_details['level1:paragraph']])) {
                                    $arr_desc[] = array(
                                        'heading' => 'Description',
                                        'text' => $record[$val_json_field_details['level1:paragraph']]
                                    );
                            }
                            $arr_node_load_data[$key_node_field_name] = $arr_desc;
                        } else if (isset($val_json_field_details['composite'])) {
                            $arr_node_load_data[$key_node_field_name] = time();
                            $str_composite = '';
                            foreach ($val_json_field_details['composite'] as $composite_key => $composite_field) {
                                if ($composite_key == 'level1') {
                                    foreach ($composite_field as $sub_field) {
                                        if (isset($record[$sub_field])) {
                                        $label = $sub_field;

                                        if (in_array($sub_field, ['bedrooms', 'bathrooms'], TRUE)) {
                                            $singular = rtrim($sub_field, 's');
                                            $label = $record[$sub_field] == 1 ? $singular : $sub_field;
                                        } else {
                                            $label = '';
                                        }

                                        $str_composite .= $record[$sub_field] . ' ' . $label . $val_json_field_details['delimiter'];
                                        }
                                    }
                                } else if ($composite_key == 'level2') {
                                    foreach ($composite_field as $sub_field) {
                                        list($level2_key, $level2_index) = explode(':', $sub_field);
                                        if (isset($record[$level2_key][$level2_index])) {
                                            $str_composite .= $record[$level2_key][$level2_index] . $val_json_field_details['delimiter'];
                                        }
                                    }
                                }   
                                $str_composite = rtrim($str_composite, $val_json_field_details['delimiter']);
                            }
                            $arr_node_load_data[$key_node_field_name] = $str_composite;
                        }
                    }
                    $arr_node_load_data['field_property_source'] = $property_name;
                    // remove all the space from field_reference_id
                    $arr_node_load_data['field_reference_id'] = str_replace(' ', '', $arr_node_load_data['field_reference_id']);

                    if($arr_node_load_data['field_reference_id'] != '' && $arr_node_load_data['field_available_from'] != '' && isset($arr_node_load_data['field_town_city']) && $arr_node_load_data['field_town_city'] != '') {
                        $your_date = strtotime($arr_node_load_data['field_available_from']);
                        $diff_days_timestamp = $your_date - time();
                        $diff_days = round($diff_days_timestamp / (60 * 60 * 24));
                        // Skip records if date is more than load_days
                        if ($diff_days <= 0 || $arr_property['load_days'] > $diff_days) {
                            $result[$arr_node_load_data['field_reference_id']] = Importer::createProperty($arr_node_load_data);
                            $counter++;
                            echo "\nReference ID : " . $arr_node_load_data['field_reference_id'] . " - Node ID : " . $result[$arr_node_load_data['field_reference_id']] . " - Diff Date : " . $diff_days;
                            Importer::writeDeleteFile($private_path_delete_process, $arr_node_load_data['field_reference_id']);
                        } else {
                            $counter_diff_date++;
                            echo "\nNot importing Reference ID : " . $arr_node_load_data['field_reference_id'] . " - Diff Date : " . $diff_days;
                        }
                    }
                }
                if (count($result) > 0) {
                    Importer::renameDeleteFile($private_path_delete_process);
                }
                // Delete processed files
                if(Importer::deleteProcessedFiles($private_path_to_process)) {
                    echo "\nProcessed files " . $private_path_to_process ." deleted successfully.";
                }
            }

            echo "\nTotal records imported ". $counter;
            echo "\nTotal records ignored due to Date Diff ". $counter_diff_date;
        }
        catch (\Exception $e) {
            echo 'Caught exception: ',  $e->getMessage(), "\n";
        }
        return $result;
    }
}
