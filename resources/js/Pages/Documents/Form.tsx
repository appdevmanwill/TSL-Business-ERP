import React from "react";
import LegacyForm from "./LegacyForm";
import DocumentStudio from "./DocumentStudio";
import { StudioDocument, StudioFormProps, StudioSettings } from "./studio-types";
type Props = React.ComponentProps<typeof LegacyForm> & Pick<StudioFormProps, "serviceContracts" | "preselectedContractId"> & {
  document?: StudioDocument | null;
  studioSettings?: StudioSettings;
  studioWarnings?: string[];
};
/** Source credits retain their specialised provenance workflow. */
export default function Form(props: Props) {
  return ["invoice", "bill", "quote", "proforma"].includes(props.type) ? (
    <DocumentStudio {...props} />
  ) : (
    <LegacyForm {...props} />
  );
}
