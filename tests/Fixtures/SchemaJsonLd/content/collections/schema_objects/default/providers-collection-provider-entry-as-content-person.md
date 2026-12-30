---
id: 1129c2ec-8d79-4c34-9e03-dcdf0deb6acc
blueprint: schema_object
title: 'Providers Collection — Provider Entry as Content (Person; IndividualPhysician)'
schema:
  type:
    - Person
    - IndividualPhysician
  properties:
    additionalName:
      mode: inherit
      value: {  }
    additionalType:
      mode: custom
      value:
        -
          value: 'https://www.wikidata.org/wiki/Q11974939'
          _id: rJK-DYuun61CjyshAy8Xz
          type: url
          enabled: true
    address:
      mode: inherit
      value: {  }
    affiliation:
      mode: inherit
      value: {  }
    agentInteractionStatistic:
      mode: inherit
      value: {  }
    alternateName:
      mode: inherit
      value: {  }
    alumniOf:
      mode: inherit
      value: {  }
    award:
      mode: inherit
      value: {  }
    birthDate:
      mode: inherit
      value: {  }
    birthPlace:
      mode: inherit
      value: {  }
    brand:
      mode: inherit
      value: {  }
    callSign:
      mode: inherit
      value: {  }
    children:
      mode: inherit
      value: {  }
    colleague:
      mode: inherit
      value: {  }
    contactPoint:
      mode: inherit
      value: {  }
    deathDate:
      mode: inherit
      value: {  }
    deathPlace:
      mode: inherit
      value: {  }
    description:
      mode: inherit
      value: {  }
    disambiguatingDescription:
      mode: inherit
      value: {  }
    email:
      mode: inherit
      value: {  }
    familyName:
      mode: inherit
      value: {  }
    faxNumber:
      mode: inherit
      value: {  }
    follows:
      mode: inherit
      value: {  }
    funder:
      mode: inherit
      value: {  }
    funding:
      mode: inherit
      value: {  }
    gender:
      mode: inherit
      value: {  }
    givenName:
      mode: inherit
      value: {  }
    hasCertification:
      mode: inherit
      value: {  }
    hasCredential:
      mode: inherit
      value: {  }
    hasOccupation:
      mode: inherit
      value: {  }
    hasOfferCatalog:
      mode: inherit
      value: {  }
    hasPOS:
      mode: inherit
      value: {  }
    height:
      mode: inherit
      value: {  }
    homeLocation:
      mode: inherit
      value: {  }
    honorificPrefix:
      mode: inherit
      value: {  }
    honorificSuffix:
      mode: inherit
      value: {  }
    identifier:
      mode: inherit
      value: {  }
    image:
      mode: inherit
      value: {  }
    interactionStatistic:
      mode: inherit
      value: {  }
    jobTitle:
      mode: inherit
      value: {  }
    knows:
      mode: inherit
      value: {  }
    knowsAbout:
      mode: inherit
      value: {  }
    knowsLanguage:
      mode: inherit
      value: {  }
    mainEntityOfPage:
      mode: inherit
      value: {  }
    makesOffer:
      mode: inherit
      value: {  }
    memberOf:
      mode: inherit
      value: {  }
    name:
      mode: inherit
      value: {  }
    nationality:
      mode: inherit
      value: {  }
    netWorth:
      mode: inherit
      value: {  }
    owns:
      mode: inherit
      value: {  }
    parent:
      mode: inherit
      value: {  }
    performerIn:
      mode: inherit
      value: {  }
    potentialAction:
      mode: inherit
      value: {  }
    pronouns:
      mode: inherit
      value: {  }
    publishingPrinciples:
      mode: inherit
      value: {  }
    relatedTo:
      mode: inherit
      value: {  }
    sameAs:
      mode: inherit
      value: {  }
    seeks:
      mode: inherit
      value: {  }
    sibling:
      mode: inherit
      value: {  }
    skills:
      mode: inherit
      value: {  }
    sponsor:
      mode: inherit
      value: {  }
    spouse:
      mode: inherit
      value: {  }
    subjectOf:
      mode: inherit
      value: {  }
    telephone:
      mode: inherit
      value: {  }
    url:
      mode: inherit
      value: {  }
    weight:
      mode: inherit
      value: {  }
    workLocation:
      mode: inherit
      value: {  }
    worksFor:
      mode: inherit
      value: {  }
    acceptedPaymentMethod:
      mode: inherit
      value: {  }
    actionableFeedbackPolicy:
      mode: inherit
      value: {  }
    additionalProperty:
      mode: inherit
      value: {  }
    aggregateRating:
      mode: inherit
      value: {  }
    alumni:
      mode: inherit
      value: {  }
    amenityFeature:
      mode: inherit
      value: {  }
    areaServed:
      mode: inherit
      value: {  }
    availableService:
      mode: inherit
      value: {  }
    branchCode:
      mode: inherit
      value: {  }
    companyRegistration:
      mode: inherit
      value: {  }
    containedInPlace:
      mode: inherit
      value: {  }
    containsPlace:
      mode: inherit
      value: {  }
    correctionsPolicy:
      mode: inherit
      value: {  }
    currenciesAccepted:
      mode: inherit
      value: {  }
    department:
      mode: inherit
      value: {  }
    dissolutionDate:
      mode: inherit
      value: {  }
    diversityPolicy:
      mode: inherit
      value: {  }
    diversityStaffingReport:
      mode: inherit
      value: {  }
    employee:
      mode: inherit
      value: {  }
    ethicsPolicy:
      mode: inherit
      value: {  }
    event:
      mode: inherit
      value: {  }
    founder:
      mode: inherit
      value: {  }
    foundingDate:
      mode: inherit
      value: {  }
    foundingLocation:
      mode: inherit
      value: {  }
    geo:
      mode: inherit
      value: {  }
    geoWithin:
      mode: inherit
      value: {  }
    hasDriveThroughService:
      mode: inherit
      value: {  }
    hasMap:
      mode: inherit
      value: {  }
    hasMemberProgram:
      mode: inherit
      value: {  }
    hasMerchantReturnPolicy:
      mode: inherit
      value: {  }
    hasProductReturnPolicy:
      mode: inherit
      value: {  }
    hasShippingService:
      mode: inherit
      value: {  }
    healthPlanNetworkId:
      mode: inherit
      value: {  }
    hospitalAffiliation:
      mode: custom
      value:
        -
          value:
            code: '{{ schema_hospital_affiliations :hospitals="clinical_hospital_affiliation" }}'
            mode: html
          _id: prov2670hospitalaffil
          type: antlers
          enabled: true
    isAcceptingNewPatients:
      mode: inherit
      value: {  }
    isAccessibleForFree:
      mode: inherit
      value: {  }
    keywords:
      mode: inherit
      value: {  }
    latitude:
      mode: inherit
      value: {  }
    legalAddress:
      mode: inherit
      value: {  }
    legalName:
      mode: inherit
      value: {  }
    legalRepresentative:
      mode: inherit
      value: {  }
    location:
      mode: inherit
      value: {  }
    logo:
      mode: inherit
      value: {  }
    longitude:
      mode: inherit
      value: {  }
    maximumAttendeeCapacity:
      mode: inherit
      value: {  }
    medicalSpecialty:
      mode: inherit
      value: {  }
    member:
      mode: inherit
      value: {  }
    nonprofitStatus:
      mode: inherit
      value: {  }
    numberOfEmployees:
      mode: inherit
      value: {  }
    occupationalCategory:
      mode: inherit
      value: {  }
    openingHours:
      mode: inherit
      value: {  }
    openingHoursSpecification:
      mode: inherit
      value: {  }
    ownershipFundingInfo:
      mode: inherit
      value: {  }
    parentOrganization:
      mode: inherit
      value: {  }
    paymentAccepted:
      mode: inherit
      value: {  }
    photo:
      mode: inherit
      value: {  }
    practicesAt:
      mode: inherit
      value: {  }
    priceRange:
      mode: inherit
      value: {  }
    publicAccess:
      mode: inherit
      value: {  }
    review:
      mode: inherit
      value: {  }
    slogan:
      mode: inherit
      value: {  }
    smokingAllowed:
      mode: inherit
      value: {  }
    specialOpeningHoursSpecification:
      mode: inherit
      value: {  }
    subOrganization:
      mode: inherit
      value: {  }
    tourBookingPage:
      mode: inherit
      value: {  }
    unnamedSourcesPolicy:
      mode: inherit
      value: {  }
updated_by: cd0a8902-c35f-474a-89f5-d360ea4ca6ae
updated_at: 1773684101
parent: 1a834c0c-f4af-4223-be3b-ee45b218cd39
---
