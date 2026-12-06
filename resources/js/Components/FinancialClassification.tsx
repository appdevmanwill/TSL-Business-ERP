const kinds = ['department', 'cost_centre', 'cost_code'] as const;
export type ClassificationKind = typeof kinds[number];
export type ClassificationField = 'department_id' | 'cost_centre_id' | 'cost_code_id';
export type ClassificationSelection = Record<ClassificationField, string>;
export type ClassificationEntry = { id: number; code: string | null; name: string; active: boolean };
export type ClassificationOptions = Record<ClassificationKind, ClassificationEntry[]>;
export type ClassificationLabels = Partial<Record<ClassificationKind, string>>;

export const classificationLabels: Record<ClassificationKind, string> = {
  department: 'Department', cost_centre: 'Cost centre', cost_code: 'Cost code',
};
export const emptyClassification: ClassificationSelection = { department_id: '', cost_centre_id: '', cost_code_id: '' };

export function sourceClassification(source?: Partial<Record<ClassificationField, number | string | null>> | null): ClassificationSelection {
  return { department_id: String(source?.department_id || ''), cost_centre_id: String(source?.cost_centre_id || ''),
    cost_code_id: String(source?.cost_code_id || '') };
}

export function FinancialClassification({ options, value, select }: {
  options?: ClassificationOptions | null; value: ClassificationSelection; select: (field: ClassificationField, value: string) => void;
}) {
  if (!options || kinds.every(kind => options[kind].length === 0)) return null;
  return <div className="workflow-grid">
    {kinds.map(kind => {
      const field = (kind + '_id') as ClassificationField;
      const entries = options[kind].filter(row => row.active || String(row.id) === value[field]);
      return entries.length > 0 && <label key={kind}>{classificationLabels[kind]}
        <select value={value[field]} onChange={event => select(field, event.target.value)}>
          <option value="">Unassigned</option>
          {entries.map(row => <option key={row.id} value={row.id}>
            {row.code && row.code + ' · '}{row.name}{!row.active && ' (archived)'}
          </option>)}
        </select>
      </label>;
    })}
  </div>;
}

export function RecordedClassification({ labels }: { labels?: ClassificationLabels }) {
  if (!labels || kinds.every(kind => !labels[kind])) return null;
  return <dl className="workflow-facts">
    {kinds.filter(kind => labels[kind]).map(kind => <Fragment key={kind}>
      <dt>{classificationLabels[kind]}</dt><dd>{labels[kind]}</dd>
    </Fragment>)}
  </dl>;
}
import { Fragment } from 'react';
import '../../css/business-workflows.css';

