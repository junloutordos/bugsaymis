// Shared HRU-31 Speaker/Topic evaluation definitions — used by both the
// in-house (Evaluate.vue) and Training/Workshop/Seminar (EvaluateTWS.vue) forms.

export const agreeFull = [
  { value: 'strongly_agree',    label: 'Strongly Agree' },
  { value: 'agree',             label: 'Agree' },
  { value: 'neutral',           label: 'Neutral' },
  { value: 'disagree',          label: 'Disagree' },
  { value: 'strongly_disagree', label: 'Strongly Disagree' },
  { value: 'not_applicable',    label: 'Not Applicable' },
]

export const topicScale = [
  { value: 'excellent',    label: 'Excellent' },
  { value: 'satisfactory', label: 'Satisfactory' },
  { value: 'low',          label: 'Low' },
]

export const speakerPartI = [
  { field: 'topic_depth_of_content',          text: 'Depth of Content' },
  { field: 'topic_scope_coverage',            text: 'Scope/Coverage' },
  { field: 'topic_relevance_appropriateness', text: 'Relevance/Appropriateness' },
]

export const speakerPartII = [
  { field: 'attainment_of_objectives',              text: 'Attainment of Topic Objectives' },
  { field: 'mastery_1_command_of_subject',          text: 'Demonstrated command of subject matter' },
  { field: 'mastery_2_pace_timing',                 text: 'Maintained comfortable pace and timing' },
  { field: 'mastery_3_theory_application_balance',  text: 'Balanced the theories/principles with applications' },
  { field: 'mastery_4_current_trends',              text: 'Presented current trends/developments related to the topic' },
  { field: 'presentation_1_listened',               text: 'Listened to what I and other attendees had to say' },
  { field: 'presentation_2_answered_questions',     text: 'Answered questions effectively' },
  { field: 'presentation_3_inspired_participation', text: 'Inspired participation of attendees' },
  { field: 'presentation_4_held_interest',          text: 'Held my interest in the topic' },
  { field: 'acceptability_as_speaker',              text: 'Acceptability of the Speaker as Resource Person' },
]

/** One blank HRU-31 answer row per speaker, for `useForm({ speakers })`. */
export function blankSpeakerRows(speakers = []) {
  return speakers.map(s => ({
    speaker_id: s.id,
    topic_depth_of_content: '', topic_scope_coverage: '', topic_relevance_appropriateness: '',
    attainment_of_objectives: '',
    mastery_1_command_of_subject: '', mastery_2_pace_timing: '',
    mastery_3_theory_application_balance: '', mastery_4_current_trends: '',
    presentation_1_listened: '', presentation_2_answered_questions: '',
    presentation_3_inspired_participation: '', presentation_4_held_interest: '',
    acceptability_as_speaker: '',
    effectiveness_reason: '', improvement_suggestions: '', other_topics_wanted: '',
  }))
}
